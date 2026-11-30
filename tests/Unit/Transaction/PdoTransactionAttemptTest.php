<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction;

use Error;
use LogicException;
use Maatify\PhpPersistence\Transaction\Command\TransactionDecisionCommand;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptCleanupStatusEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptConnectionObservationEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptFailureStageEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt;
use Maatify\PhpPersistence\Transaction\Repository\TransactionAttemptConnection;
use Maatify\PhpPersistence\Transaction\Repository\TransactionAttemptEvidence;
use Maatify\PhpPersistence\Tests\Support\Transaction\TransactionAttemptFalseCloseStatement;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Throwable;

final class PdoTransactionAttemptTest extends TestCase
{
    public function testSubclassIsRefusedBeforeAnyDriverCallInBothModesAndTheAttemptIsConsumed(): void
    {
        // An uninitialized subclass would fail on any driver call: refusal must come first.
        $subclass = new class extends PDO {
            public function __construct() {}
        };

        foreach (['run', 'runWithDecision'] as $mode) {
            $attempt = new PdoTransactionAttempt();
            $before = $attempt->settlement();
            self::assertNull($before);
            $called = false;
            $callback = static function () use (&$called): TransactionDecisionCommand {
                $called = true;

                return TransactionDecisionCommand::apply();
            };

            $failure = $this->thrownBy(static fn() => $attempt->{$mode}($subclass, $callback));

            self::assertInstanceOf(InvalidTransactionConfigurationException::class, $failure, $mode);
            self::assertFalse($called);
            $receipt = $attempt->settlement();
            self::assertNotNull($receipt);
            self::assertSame([
                'ownership' => 'NOT_ADMITTED',
                'operationOutcome' => 'NOT_RUN',
                'transactionOutcome' => 'NOT_STARTED',
                'connectionObservation' => 'NOT_OBSERVED',
                'hostAction' => 'NONE',
                'failureStage' => 'ADMISSION',
                'cleanupStatus' => 'NOT_NEEDED',
                'failureSqlState' => null,
                'failureDriverCode' => null,
                'cleanupFailureStage' => null,
                'cleanupSqlState' => null,
                'cleanupDriverCode' => null,
            ], $receipt->jsonSerialize());

            $previous = ini_get('zend.exception_ignore_args');
            ini_set('zend.exception_ignore_args', '0');
            try {
                $second = $this->thrownBy(static fn() => $attempt->run($subclass, $callback));
            } finally {
                ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
            }
            self::assertInstanceOf(LogicException::class, $second);
            self::assertSame($receipt, $attempt->settlement(), 'A rejected repeat never overwrites the receipt.');
            foreach ($second->getTrace() as $frame) {
                if (($frame['class'] ?? '') === PdoTransactionAttempt::class) {
                    self::assertNotContains($subclass, $frame['args'] ?? [], 'A repeated call drops the driver before its refusal.');
                }
            }
        }
    }

    public function testCloneAndSerializationAreRejected(): void
    {
        $attempt = new PdoTransactionAttempt();

        self::assertInstanceOf(Error::class, $this->thrownBy(static fn() => clone($attempt)));
        self::assertInstanceOf(LogicException::class, $this->thrownBy(static fn() => serialize($attempt)));
        self::assertInstanceOf(LogicException::class, $this->thrownBy(static fn() => unserialize('O:' . strlen(PdoTransactionAttempt::class) . ':"' . PdoTransactionAttempt::class . '":0:{}')));
        self::assertNull($attempt->settlement());
    }

    public function testDecisionCommandKeepsItsPayloadUnchanged(): void
    {
        $payload = new stdClass();
        $apply = TransactionDecisionCommand::apply($payload);
        $discard = TransactionDecisionCommand::discard(false);

        self::assertTrue($apply->isApply);
        self::assertSame($payload, $apply->payload);
        self::assertFalse($discard->isApply);
        self::assertFalse($discard->payload);
        self::assertNull(TransactionDecisionCommand::apply()->payload);
    }

    public function testAcknowledgedEndIsMonotonicAndAStartedTransactionIsNeverNotStarted(): void
    {
        $committed = new TransactionAttemptEvidence();
        $committed->own(TransactionAttemptOwnershipEnum::Owned);
        $committed->startSent();
        $committed->callbackStarted();
        $committed->ended(TransactionAttemptTransactionOutcomeEnum::Committed, TransactionAttemptOperationOutcomeEnum::Committed);
        $committed->enter(TransactionAttemptFailureStageEnum::ConfirmAfterEnd);
        $committed->failed(new PDOException('lost'));
        $committed->finish(TransactionAttemptConnectionObservationEnum::Unconfirmed, TransactionAttemptHostActionEnum::StopAndReconcileConnection);
        $receipt = $committed->settle();
        self::assertSame(
            [TransactionAttemptTransactionOutcomeEnum::Committed, TransactionAttemptOperationOutcomeEnum::Committed, TransactionAttemptCleanupStatusEnum::NotNeeded],
            [$receipt->transactionOutcome, $receipt->operationOutcome, $receipt->cleanupStatus],
        );

        $started = new TransactionAttemptEvidence();
        $started->own(TransactionAttemptOwnershipEnum::Owned);
        $started->startSent();
        $started->enter(TransactionAttemptFailureStageEnum::Begin);
        $started->failed(new RuntimeException('begin lost'));
        $started->finish(TransactionAttemptConnectionObservationEnum::Unconfirmed, TransactionAttemptHostActionEnum::StopAndReconcileConnection);
        $startedReceipt = $started->settle();
        self::assertSame(
            [TransactionAttemptTransactionOutcomeEnum::Unknown, TransactionAttemptOperationOutcomeEnum::NotRun, TransactionAttemptCleanupStatusEnum::Unconfirmed],
            [$startedReceipt->transactionOutcome, $startedReceipt->operationOutcome, $startedReceipt->cleanupStatus],
        );
    }

    public function testLostKeepsAnAcknowledgedUndoAndForgetsOnlyPendingWork(): void
    {
        $undone = new TransactionAttemptEvidence();
        $undone->own(TransactionAttemptOwnershipEnum::HostSavepoint);
        $undone->callbackStarted();
        $undone->undone();
        $undone->lost();
        $undone->finish(TransactionAttemptConnectionObservationEnum::IdleObserved, TransactionAttemptHostActionEnum::ResolveHostScope);
        $receipt = $undone->settle();
        self::assertSame([TransactionAttemptOperationOutcomeEnum::LocalUndone, TransactionAttemptTransactionOutcomeEnum::Lost], [$receipt->operationOutcome, $receipt->transactionOutcome]);

        $pending = new TransactionAttemptEvidence();
        $pending->own(TransactionAttemptOwnershipEnum::HostSavepoint);
        $pending->callbackStarted();
        $pending->pendingHost(true);
        $pending->lost();
        $pending->finish(TransactionAttemptConnectionObservationEnum::IdleObserved, TransactionAttemptHostActionEnum::ResolveHostScope);
        self::assertSame(TransactionAttemptOperationOutcomeEnum::Unknown, $pending->settle()->operationOutcome);
    }

    public function testFirstFailureAndFirstCleanupFailureAreLatchedWithFactsFromTheFailedCall(): void
    {
        $driver = new PDOException('lost');
        $driver->errorInfo = ['HY000', 2013, 'Lost connection'];
        $evidence = new TransactionAttemptEvidence();
        $evidence->own(TransactionAttemptOwnershipEnum::Owned);
        $evidence->enter(TransactionAttemptFailureStageEnum::Callback);
        $evidence->failed(new RuntimeException('callback'), ['42000', 1064]);
        $evidence->enter(TransactionAttemptFailureStageEnum::Rollback);
        $evidence->failed($driver);
        $evidence->cleanupFailed(TransactionAttemptFailureStageEnum::Rollback, $driver);
        $evidence->cleanupFailed(TransactionAttemptFailureStageEnum::ConfirmAfterEnd, new RuntimeException('later'), ['HY000', 2006]);
        $receipt = $evidence->settle();

        self::assertSame(TransactionAttemptFailureStageEnum::Callback, $receipt->failureStage);
        self::assertSame(['42000', 1064], [$receipt->failureSqlState, $receipt->failureDriverCode], 'Facts recorded at a holder call are kept with the first failure.');
        self::assertSame([TransactionAttemptFailureStageEnum::Rollback, 'HY000', 2013], [$receipt->cleanupFailureStage, $receipt->cleanupSqlState, $receipt->cleanupDriverCode]);
        self::assertSame(TransactionAttemptCleanupStatusEnum::Unconfirmed, $receipt->cleanupStatus);

        $invalid = new TransactionAttemptEvidence();
        $invalid->failed(new RuntimeException('x'), ['00000', 0]);
        $invalidReceipt = $invalid->settle();
        self::assertSame([null, null], [$invalidReceipt->failureSqlState, $invalidReceipt->failureDriverCode], 'No code is invented from a success state.');
    }

    public function testUnfinishedAttemptGetsAConservativeReceipt(): void
    {
        $evidence = new TransactionAttemptEvidence();
        $evidence->own(TransactionAttemptOwnershipEnum::HostSavepoint);
        $evidence->enter(TransactionAttemptFailureStageEnum::Callback);
        $evidence->callbackStarted();

        self::assertSame([
            'ownership' => 'HOST_SAVEPOINT',
            'operationOutcome' => 'UNKNOWN',
            'transactionOutcome' => 'UNKNOWN',
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => 'CALLBACK',
            'cleanupStatus' => 'UNCONFIRMED',
            'failureSqlState' => null,
            'failureDriverCode' => null,
            'cleanupFailureStage' => null,
            'cleanupSqlState' => null,
            'cleanupDriverCode' => null,
        ], $evidence->settle()->jsonSerialize());
    }

    public function testHolderFactsComeFromTheFailingObjectAndAreClearedByTheNextCall(): void
    {
        $statement = (new \ReflectionClass(TransactionAttemptFalseCloseStatement::class))->newInstanceWithoutConstructor();
        $pdo = new class ($statement) extends PDO {
            public bool $failQuery = false;

            public function __construct(private readonly PDOStatement $statement) {}

            public function exec(string $statement): int|false
            {
                return false;
            }

            /** @return array{string, int, string} */
            public function errorInfo(): array
            {
                return ['42000', 1064, 'connection diagnostic'];
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                return $this->failQuery ? false : $this->statement;
            }

            public function inTransaction(): bool
            {
                return false;
            }
        };
        $connection = new TransactionAttemptConnection($pdo);

        self::assertFalse($connection->exec('SAVEPOINT x'));
        self::assertSame(['42000', 1064], $connection->failureFacts(), 'A failed PDO call records the PDO errorInfo.');
        self::assertFalse($connection->inTransaction());
        self::assertSame([null, null], $connection->failureFacts(), 'A later call never inherits an earlier diagnostic.');
        self::assertNull($connection->rows('SELECT 1'));
        self::assertSame(['HY000', 2014], $connection->failureFacts(), 'A failed release records the statement errorInfo.');
        $pdo->failQuery = true;
        self::assertNull($connection->rows('SELECT 1'));
        self::assertSame(['42000', 1064], $connection->failureFacts());
    }

    private function thrownBy(callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $failure) {
            return $failure;
        }

        self::fail('Expected a Throwable.');
    }
}
