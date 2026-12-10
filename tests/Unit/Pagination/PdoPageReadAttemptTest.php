<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Pagination;

use Error;
use LogicException;
use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\Enum\PageReadCleanupStatusEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadFailureStageEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadScopeEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadTransactionOutcomeEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConsistencyEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConnectionObservationEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadHostActionEnum;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\Exception\InvalidPaginationQueryException;
use Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException;
use Maatify\PhpPersistence\Pagination\Exception\SnapshotPaginationException;
use Maatify\PhpPersistence\Pagination\Repository\PageReadEvidence;
use Maatify\PhpPersistence\Pagination\Repository\PaginationConnection;
use Maatify\PhpPersistence\Pagination\Repository\PaginationStatement;
use Maatify\PhpPersistence\Pagination\Repository\PdoPageReadAttempt;
use Maatify\PhpPersistence\Pagination\Repository\SnapshotReadResources;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;
use Maatify\PhpPersistence\Tests\Support\Pagination\PageReadFactsStatement;
use Maatify\PhpPersistence\Tests\Support\Pagination\PageReadFalseCloseStatement;
use Maatify\PhpPersistence\Tests\Support\Pagination\PageReadThrowingCloseStatement;
use Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\HostRaisedPdoException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SensitiveParameterValue;
use Throwable;

final class PdoPageReadAttemptTest extends TestCase
{
    public function testSubclassIsRefusedBeforeAnyDriverCallAndTheAttemptIsConsumed(): void
    {
        // An uninitialized subclass would fail on any driver call: refusal must come first.
        $subclass = new class extends PDO {
            public function __construct() {}
        };
        $attempt = new PdoPageReadAttempt();
        $before = $attempt->settlement();
        self::assertNull($before);

        $failure = $this->thrownBy(fn() => $this->runPage($attempt, $subclass));

        self::assertInstanceOf(InvalidPaginationQueryException::class, $failure);
        $receipt = $attempt->settlement();
        self::assertNotNull($receipt);
        self::assertSame([
            'scope' => 'NOT_ADMITTED',
            'consistency' => 'NOT_ESTABLISHED',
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
            $second = $this->thrownBy(fn() => $this->runPage($attempt, $subclass));
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }
        self::assertInstanceOf(LogicException::class, $second);
        self::assertSame($receipt, $attempt->settlement(), 'A rejected repeat never overwrites the receipt.');
        foreach ($second->getTrace() as $frame) {
            if (($frame['class'] ?? '') === PdoPageReadAttempt::class) {
                self::assertNotContains($subclass, $frame['args'] ?? [], 'A repeated call drops the driver before its refusal.');
            }
        }
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testAnotherDriverIsRefusedWithoutDriverFramesInTheTrace(): void
    {
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $attempt = new PdoPageReadAttempt();
            $failure = $this->thrownBy(fn() => $this->runPage($attempt, new PDO('sqlite::memory:')));
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }

        self::assertInstanceOf(InvalidPaginationQueryException::class, $failure);
        self::assertSame(PageReadFailureStageEnum::Admission, $attempt->settlement()?->failureStage);
        foreach ($failure->getTrace() as $frame) {
            if (! str_starts_with($frame['class'] ?? '', 'Maatify\\PhpPersistence\\Pagination\\')) {
                continue;
            }
            foreach ($frame['args'] ?? [] as $argument) {
                $value = $argument instanceof SensitiveParameterValue ? $argument->getValue() : $argument;
                self::assertNotInstanceOf(PDO::class, $value, $frame['function']);
                self::assertNotInstanceOf(PDOStatement::class, $value, $frame['function']);
            }
        }
    }

    public function testCloneAndSerializationAreRejected(): void
    {
        $attempt = new PdoPageReadAttempt();

        self::assertInstanceOf(Error::class, $this->thrownBy(static fn() => clone($attempt)));
        self::assertInstanceOf(LogicException::class, $this->thrownBy(static fn() => serialize($attempt)));
        self::assertInstanceOf(LogicException::class, $this->thrownBy(static fn() => unserialize('O:' . strlen(PdoPageReadAttempt::class) . ':"' . PdoPageReadAttempt::class . '":0:{}')));
        self::assertNull($attempt->settlement());
    }

    public function testResourcesKeepC1ExceptionsByDefaultAndMapForOtherCapabilities(): void
    {
        $statement = $this->closeFailingStatement();
        $default = new SnapshotReadResources();
        $default->track($statement);
        self::assertTrue($default->isOutstanding());
        self::assertInstanceOf(SnapshotPaginationException::class, $this->thrownBy(static fn() => $default->release()));
        self::assertTrue($default->isOutstanding(), 'A failed release stays outstanding.');
        self::assertInstanceOf(SnapshotPaginationException::class, $this->thrownBy(static fn() => $default->release()), 'A second release is not attempted.');

        $mapped = new SnapshotReadResources(static fn(string $message): Throwable => new PaginationExecutionException($message));
        $mapped->track($this->closeFailingStatement());
        self::assertInstanceOf(PaginationExecutionException::class, $this->thrownBy(static fn() => $mapped->release()));
        self::assertInstanceOf(PaginationExecutionException::class, $this->thrownBy(fn() => $mapped->track($this->closeFailingStatement())));
    }

    public function testAcknowledgedEndIsMonotonicAndAStartedScopeIsNeverReportedAsNotStarted(): void
    {
        $evidence = new PageReadEvidence();
        $evidence->scope(PageReadScopeEnum::Owned);
        $evidence->startSent();
        $evidence->enter(PageReadFailureStageEnum::Commit);
        $evidence->acknowledged(PageReadTransactionOutcomeEnum::Committed);
        $evidence->enter(PageReadFailureStageEnum::ConfirmAfterEnd);
        $evidence->failed(new PDOException('lost'));
        $evidence->finish(PageReadConsistencyEnum::NotEstablished, PageReadConnectionObservationEnum::Unconfirmed, PageReadHostActionEnum::StopAndReconcileConnection);
        self::assertSame(PageReadTransactionOutcomeEnum::Committed, $evidence->settle()->transactionOutcome);

        $started = new PageReadEvidence();
        $started->scope(PageReadScopeEnum::Owned);
        $started->startSent();
        $started->enter(PageReadFailureStageEnum::Start);
        $started->failed(new RuntimeException('start lost'));
        $started->finish(PageReadConsistencyEnum::NotEstablished, PageReadConnectionObservationEnum::Unconfirmed, PageReadHostActionEnum::StopAndReconcileConnection);
        self::assertSame(PageReadTransactionOutcomeEnum::Unknown, $started->settle()->transactionOutcome);
    }

    public function testDriverFactsAreCapturedOnlyWhenWellFormed(): void
    {
        $driver = new PDOException('driver');
        $driver->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
        $evidence = new PageReadEvidence();
        $evidence->failed($driver);
        $evidence->cleanupFailed(PageReadFailureStageEnum::Rollback, new RuntimeException('library'), ['00000', 0]);
        $receipt = $evidence->settle();

        self::assertSame(['HY000', 2006], [$receipt->failureSqlState, $receipt->failureDriverCode]);
        self::assertSame([null, null], [$receipt->cleanupSqlState, $receipt->cleanupDriverCode], 'No code is invented from a success state.');
        self::assertSame(PageReadFailureStageEnum::Rollback, $receipt->cleanupFailureStage);
    }

    public function testUnfinishedAttemptGetsAConservativeReceipt(): void
    {
        $evidence = new PageReadEvidence();
        $evidence->scope(PageReadScopeEnum::Owned);
        $evidence->startSent();
        $evidence->enter(PageReadFailureStageEnum::Read);

        self::assertSame([
            'scope' => 'OWNED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => 'UNKNOWN',
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => 'READ',
            'cleanupStatus' => 'UNCONFIRMED',
            'failureSqlState' => null,
            'failureDriverCode' => null,
            'cleanupFailureStage' => null,
            'cleanupSqlState' => null,
            'cleanupDriverCode' => null,
        ], $evidence->settle()->jsonSerialize());
    }

    public function testTrackerKeepsTheFirstFailedReleaseAndNeverClosesAgain(): void
    {
        $resources = new SnapshotReadResources(static fn(string $message): Throwable => new PaginationExecutionException($message));
        self::assertNull($resources->releaseFailure());
        $resources->track($this->closeFailingStatement());

        $first = $this->thrownBy(static fn() => $resources->release());
        $second = $this->thrownBy(static fn() => $resources->release());

        self::assertSame('Could not release snapshot read resources.', $first->getMessage());
        self::assertSame($first, $resources->releaseFailure(), 'The first failed release is the recorded one.');
        self::assertNotSame($first, $second);
        self::assertSame($first, $resources->releaseFailure(), 'A later release call never replaces it.');

        $throwing = new SnapshotReadResources();
        $throwing->track(new PaginationStatement((new \ReflectionClass(PageReadThrowingCloseStatement::class))->newInstanceWithoutConstructor()));
        $thrown = $this->thrownBy(static fn() => $throwing->release());
        self::assertSame($thrown, $throwing->releaseFailure(), 'A thrown close is kept with its identity.');
    }

    public function testFailureFactsComeFromTheFailingObjectAtTheCall(): void
    {
        $statement = (new \ReflectionClass(PageReadFactsStatement::class))->newInstanceWithoutConstructor();
        $pdo = new class ($statement) extends PDO {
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

            /** @param array<array-key, mixed> $options */
            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                return str_contains($query, 'fail') ? false : $this->statement;
            }
        };
        $connection = new PaginationConnection($pdo, true);

        self::assertSame([null, null], $connection->failureFacts());
        self::assertFalse($connection->exec('SET x'));
        self::assertSame(['42000', 1064], $connection->failureFacts(), 'A failed PDO call records the PDO errorInfo.');
        self::assertNull($connection->prepare('fail'));
        self::assertSame(['42000', 1064], $connection->failureFacts());
        $prepared = $connection->prepare('SELECT 1');
        self::assertNotNull($prepared);
        self::assertSame([null, null], $connection->failureFacts(), 'A successful call clears earlier facts.');
        self::assertFalse($prepared->closeCursor());
        self::assertSame(['HY000', 2014], $connection->failureFacts(), 'A failed statement call records the statement errorInfo, not the connection one.');
        self::assertSame(1, $prepared->columnCount());
        self::assertSame([null, null], $connection->failureFacts(), 'A later call never inherits an earlier diagnostic.');

        $raw = new PaginationConnection($pdo);
        self::assertFalse($raw->exec('SET x'));
        self::assertSame([null, null], $raw->failureFacts(), 'Other engine callers keep their driver call sequence: nothing is captured.');
    }

    public function testFirstFailureAndFirstCleanupFailureAreLatchedAndCleanupStatusIsDerived(): void
    {
        $driver = new PDOException('lost');
        $driver->errorInfo = ['HY000', 2013, 'Lost connection'];
        $evidence = new PageReadEvidence();
        $evidence->scope(PageReadScopeEnum::Owned);
        $evidence->startSent();
        $evidence->enter(PageReadFailureStageEnum::Read);
        $evidence->failed(new RuntimeException('mapper'));
        $evidence->enter(PageReadFailureStageEnum::Rollback);
        $evidence->failed($driver);
        $evidence->cleanupFailed(PageReadFailureStageEnum::Rollback, $driver);
        $evidence->cleanupFailed(PageReadFailureStageEnum::CursorRelease, new RuntimeException('later'), ['HY000', 2006]);
        $evidence->cleanupUnresolved();
        $receipt = $evidence->settle();

        self::assertSame(PageReadFailureStageEnum::Read, $receipt->failureStage, 'The first failure is kept.');
        self::assertSame([null, null], [$receipt->failureSqlState, $receipt->failureDriverCode], 'A mapper failure has no driver facts.');
        self::assertSame(
            [PageReadFailureStageEnum::Rollback, 'HY000', 2013],
            [$receipt->cleanupFailureStage, $receipt->cleanupSqlState, $receipt->cleanupDriverCode],
            'The first cleanup failure is kept with its own facts.',
        );
        self::assertSame(PageReadCleanupStatusEnum::Unconfirmed, $receipt->cleanupStatus);

        $confirmed = new PageReadEvidence();
        $confirmed->scope(PageReadScopeEnum::HostManaged);
        $confirmed->cleanupConfirmed();
        $confirmed->finish(PageReadConsistencyEnum::NotEstablished, PageReadConnectionObservationEnum::ActiveObserved, PageReadHostActionEnum::ResolveHostScope);
        self::assertSame(PageReadCleanupStatusEnum::Confirmed, $confirmed->settle()->cleanupStatus, 'Required cleanup that was confirmed.');

        $open = new PageReadEvidence();
        $open->scope(PageReadScopeEnum::Owned);
        $open->startSent();
        $open->cleanupConfirmed();
        $open->finish(PageReadConsistencyEnum::NotEstablished, PageReadConnectionObservationEnum::Unconfirmed, PageReadHostActionEnum::StopAndReconcileConnection);
        $openReceipt = $open->settle();
        self::assertSame(PageReadCleanupStatusEnum::Unconfirmed, $openReceipt->cleanupStatus, 'An owned scope that may be open is never NOT_NEEDED.');
        self::assertNull($openReceipt->cleanupFailureStage, 'No cleanup command was sent.');

        $ended = new PageReadEvidence();
        $ended->scope(PageReadScopeEnum::Owned);
        $ended->startSent();
        $ended->acknowledged(PageReadTransactionOutcomeEnum::Committed);
        $ended->finish(PageReadConsistencyEnum::NotEstablished, PageReadConnectionObservationEnum::Unconfirmed, PageReadHostActionEnum::StopAndReconcileConnection);
        $endedReceipt = $ended->settle();
        self::assertSame([PageReadTransactionOutcomeEnum::Committed, PageReadCleanupStatusEnum::NotNeeded], [$endedReceipt->transactionOutcome, $endedReceipt->cleanupStatus], 'No rollback is owed after an acknowledged end.');
    }

    /**
     * SD-R01: reading a failure's diagnostics is best effort. When the accessor throws,
     * the recorded facts fall back to the boundary facts (or stay empty) and no code is invented.
     */
    public function testUnreadableDiagnosticsFallBackToBoundaryFactsAndNeverThrow(): void
    {
        $evidence = new PageReadEvidence();
        $evidence->scope(PageReadScopeEnum::Owned);
        $evidence->startSent();
        $evidence->enter(PageReadFailureStageEnum::Read);
        $first = new HostRaisedPdoException('first');
        $evidence->failed($first, ['HY000', 2013]);
        $evidence->cleanupFailed(PageReadFailureStageEnum::Rollback, new HostRaisedPdoException('cleanup'), ['08S01', 2006]);
        $receipt = $evidence->settle();

        self::assertGreaterThan(0, $first->accessorReads, 'Witness control: a driver-boundary failure does reach the accessor, so the witness observes access.');

        self::assertSame([PageReadFailureStageEnum::Read, 'HY000', 2013], [$receipt->failureStage, $receipt->failureSqlState, $receipt->failureDriverCode]);
        self::assertSame([PageReadFailureStageEnum::Rollback, '08S01', 2006], [$receipt->cleanupFailureStage, $receipt->cleanupSqlState, $receipt->cleanupDriverCode]);

        $empty = new PageReadEvidence();
        $empty->scope(PageReadScopeEnum::Owned);
        $empty->enter(PageReadFailureStageEnum::Read);
        $empty->failed(new HostRaisedPdoException('first'));
        $empty->cleanupFailed(PageReadFailureStageEnum::Rollback, new HostRaisedPdoException('cleanup'));
        $emptyReceipt = $empty->settle();

        self::assertSame(PageReadFailureStageEnum::Read, $emptyReceipt->failureStage);
        self::assertSame([null, null, null, null], [$emptyReceipt->failureSqlState, $emptyReceipt->failureDriverCode, $emptyReceipt->cleanupSqlState, $emptyReceipt->cleanupDriverCode], 'No driver facts are invented.');
        self::assertSame(PageReadFailureStageEnum::Rollback, $emptyReceipt->cleanupFailureStage);
    }

    public function testMapperFailureLatchesReadWithNoFactsAndDriverFailuresKeepTheirDiagnostics(): void
    {
        // F146-05: a latched mapper failure is never replaced and takes no facts, even when a
        // later failed() call carries a readable, valid PDOException for the same boundary.
        $mapper = new PageReadEvidence();
        $mapper->scope(PageReadScopeEnum::Owned);
        $mapper->enter(PageReadFailureStageEnum::Read);
        $mapper->mapperFailed();
        $witnessed = new HostRaisedPdoException('mapper');
        $mapper->failed($witnessed, ['HY000', 2013]);
        self::assertSame(0, $witnessed->accessorReads, 'A latched mapper failure never reads the Throwable diagnostics.');
        $readable = new PDOException('mapper');
        $readable->errorInfo = ['23000', 1062, 'dup'];
        $mapper->failed($readable, ['HY000', 2013]);
        $receipt = $mapper->settle();
        self::assertSame([PageReadFailureStageEnum::Read, null, null], [$receipt->failureStage, $receipt->failureSqlState, $receipt->failureDriverCode]);

        // A genuine driver failure keeps the existing precedence and filtering.
        $driver = new PageReadEvidence();
        $driver->scope(PageReadScopeEnum::Owned);
        $driver->enter(PageReadFailureStageEnum::Read);
        $driver->failed($readable, ['HY000', 2013]);
        $driverReceipt = $driver->settle();
        self::assertSame(['23000', 1062], [$driverReceipt->failureSqlState, $driverReceipt->failureDriverCode]);

        $returned = new PageReadEvidence();
        $returned->enter(PageReadFailureStageEnum::Read);
        $returned->failed(new RuntimeException('false return'), ['08S01', 2006]);
        self::assertSame(['08S01', 2006], [$returned->settle()->failureSqlState, $returned->settle()->failureDriverCode]);
    }

    private function closeFailingStatement(): PaginationStatement
    {
        $statement = (new \ReflectionClass(PageReadFalseCloseStatement::class))->newInstanceWithoutConstructor();

        return new PaginationStatement($statement);
    }

    private function runPage(PdoPageReadAttempt $attempt, PDO $pdo): void
    {
        $attempt->run(
            $pdo,
            new PdoPaginationQueryDescriptor('SELECT COUNT(*) FROM t', [], 'SELECT COUNT(*) FROM t', [], 'SELECT id FROM t', []),
            new PageRequest(),
            new PaginationConfig(new SortWhitelist(['id' => 'id']), 'id', SortDirectionEnum::Asc, 'id', SortDirectionEnum::Asc),
            static fn(array $row): array => $row,
        );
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
