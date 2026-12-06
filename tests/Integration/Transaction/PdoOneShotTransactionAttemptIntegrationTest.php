<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use ArrayObject;
use Error;
use LogicException;
use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Transaction\Command\TransactionDecisionCommand;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoOneShotTransactionAttempt;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Real-database evidence that the one-shot facade reaches the same engine and
 * receipts as the deprecated facade (#136 U1). The full historical matrix stays
 * with {@see PdoTransactionAttemptIntegrationTest}; this suite pins the wiring
 * of the replacement through the owned and the Host savepoint paths.
 */
final class PdoOneShotTransactionAttemptIntegrationTest extends IntegrationTestCase
{
    private const NO_FAILURE = [
        'failureStage' => null,
        'cleanupStatus' => 'NOT_NEEDED',
        'failureSqlState' => null,
        'failureDriverCode' => null,
        'cleanupFailureStage' => null,
        'cleanupSqlState' => null,
        'cleanupDriverCode' => null,
    ];

    /** @return iterable<string, array{mixed}> */
    public static function payloads(): iterable
    {
        yield 'integer' => [7];
        yield 'false' => [false];
        yield 'null' => [null];
        yield 'object' => [new stdClass()];
        yield 'decision command is an ordinary payload' => [TransactionDecisionCommand::discard('kept')];
    }

    #[DataProvider('payloads')]
    public function testOwnedRunCommitsAndReturnsEveryPayloadUnchanged(mixed $payload): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $session = $this->scalar($pdo, 'SELECT CONNECTION_ID()');
        $attempt = new PdoOneShotTransactionAttempt();

        $result = $attempt->run($pdo, static function () use ($pdo, $table, $payload): mixed {
            $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");

            return $payload;
        });

        self::assertSame($payload, $result);
        self::assertSame([
            'ownership' => 'OWNED',
            'operationOutcome' => 'COMMITTED',
            'transactionOutcome' => 'COMMITTED',
            'connectionObservation' => 'IDLE_OBSERVED',
            'hostAction' => 'NONE',
        ] + self::NO_FAILURE, $this->receipt($attempt));
        self::assertSame([10], $this->values($observer, $table));
        self::assertFalse($pdo->inTransaction());
        self::assertSame($session, $this->scalar($pdo, 'SELECT CONNECTION_ID()'));
    }

    /** @return iterable<string, array{bool}> */
    public static function decisions(): iterable
    {
        yield 'apply' => [true];
        yield 'discard' => [false];
    }

    #[DataProvider('decisions')]
    public function testOwnedDecisionAppliesOrDiscardsAndReturnsThePayload(bool $apply): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $attempt = new PdoOneShotTransactionAttempt();
        $payload = new stdClass();

        $result = $attempt->runWithDecision($pdo, static function () use ($pdo, $table, $apply, $payload): TransactionDecisionCommand {
            $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");

            return $apply ? TransactionDecisionCommand::apply($payload) : TransactionDecisionCommand::discard($payload);
        });

        self::assertSame($payload, $result);
        self::assertSame([
            'ownership' => 'OWNED',
            'operationOutcome' => $apply ? 'COMMITTED' : 'ROLLED_BACK',
            'transactionOutcome' => $apply ? 'COMMITTED' : 'ROLLED_BACK',
            'connectionObservation' => 'IDLE_OBSERVED',
            'hostAction' => 'NONE',
        ] + self::NO_FAILURE, $this->receipt($attempt));
        self::assertSame($apply ? [10] : [], $this->values($observer, $table));
    }

    public function testOwnedFailureKeepsTheOriginalEngineThrowableAndRollsBack(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $observer->exec("INSERT INTO `$table` (id, v) VALUES (1, 99)");
        $pdo = $this->connect();
        $attempt = new PdoOneShotTransactionAttempt();

        /** @var ArrayObject<int, PDOException> $seen */
        $seen = new ArrayObject();
        $failure = $this->thrownBy(static fn() => $attempt->run($pdo, static function () use ($pdo, $table, $seen): void {
            $pdo->exec("INSERT INTO `$table` (id, v) VALUES (2, 20)");
            try {
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
            } catch (PDOException $caught) {
                $seen[] = $caught;

                throw $caught;
            }
        }));

        self::assertCount(1, $seen, 'The callback saw one genuine driver error.');
        self::assertInstanceOf(PDOException::class, $failure);
        self::assertSame(['23000', 1062], [$failure->errorInfo[0] ?? null, $failure->errorInfo[1] ?? null]);
        self::assertSame($seen[0], $failure, 'The escaping object is exactly the driver error the callback saw.');
        self::assertSame([
            'ownership' => 'OWNED',
            'operationOutcome' => 'ROLLED_BACK',
            'transactionOutcome' => 'ROLLED_BACK',
            'connectionObservation' => 'IDLE_OBSERVED',
            'hostAction' => 'NONE',
            'failureStage' => 'CALLBACK',
            'cleanupStatus' => 'CONFIRMED',
            'failureSqlState' => '23000',
            'failureDriverCode' => 1062,
        ] + array_slice(self::NO_FAILURE, 4), $this->receipt($attempt));
        self::assertSame([99], $this->values($observer, $table));
    }

    public function testAnExternalLogicExceptionFromTheCallbackKeepsItsIdentityAndPrecedence(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $attempt = new PdoOneShotTransactionAttempt();
        $primary = new LogicException('Host failure');

        $failure = $this->thrownBy(static fn() => $attempt->run($pdo, static function () use ($pdo, $table, $primary): void {
            $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");

            throw $primary;
        }));

        self::assertSame($primary, $failure, 'A genuine external LogicException is never wrapped or replaced.');
        self::assertFalse(self::derives(get_class($failure), TransactionLifecycleException::class));
        self::assertSame('ROLLED_BACK', $this->receipt($attempt)['operationOutcome']);
        self::assertSame([], $this->values($observer, $table));
    }

    public function testHostSavepointApplyKeepsTheWorkPendingForTheHost(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        self::assertTrue($pdo->beginTransaction());
        $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
        $attempt = new PdoOneShotTransactionAttempt();

        $result = $attempt->run($pdo, static fn(): int|false => $pdo->exec("INSERT INTO `$table` (id, v) VALUES (2, 20)"));

        self::assertSame(1, $result);
        self::assertSame([
            'ownership' => 'HOST_SAVEPOINT',
            'operationOutcome' => 'PENDING_HOST',
            'transactionOutcome' => 'NOT_OWNED_PENDING',
            'connectionObservation' => 'ACTIVE_OBSERVED',
            'hostAction' => 'NONE',
        ] + self::NO_FAILURE, $this->receipt($attempt));
        self::assertTrue($pdo->inTransaction(), 'The Host transaction is never ended by the attempt.');
        self::assertSame([], $this->values($observer, $table));
        self::assertTrue($pdo->commit());
        self::assertSame([10, 20], $this->values($observer, $table));
    }

    public function testHostSavepointDiscardReturnsThePayloadAndKeepsEarlierHostWrites(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        self::assertTrue($pdo->beginTransaction());
        $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
        $attempt = new PdoOneShotTransactionAttempt();
        $payload = new stdClass();

        $result = $attempt->runWithDecision($pdo, static function () use ($pdo, $table, $payload): TransactionDecisionCommand {
            $pdo->exec("INSERT INTO `$table` (id, v) VALUES (2, 20)");

            return TransactionDecisionCommand::discard($payload);
        });

        self::assertSame($payload, $result, 'The discard payload is returned unchanged.');
        self::assertSame([
            'ownership' => 'HOST_SAVEPOINT',
            'operationOutcome' => 'LOCAL_UNDONE',
            'transactionOutcome' => 'NOT_OWNED_PENDING',
            'connectionObservation' => 'ACTIVE_OBSERVED',
            'hostAction' => 'NONE',
        ] + self::NO_FAILURE, $this->receipt($attempt));
        self::assertTrue($pdo->inTransaction());
        self::assertSame([10], $this->values($pdo, $table), 'Only the operation was undone.');
        self::assertTrue($pdo->commit());
        self::assertSame([10], $this->values($observer, $table));
    }

    public function testHostSavepointCallbackFailureKeepsTheOriginalThrowableAndEarlierHostWrites(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        self::assertTrue($pdo->beginTransaction());
        $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
        $attempt = new PdoOneShotTransactionAttempt();
        $primary = new RuntimeException('operation rejected');

        $work = static function () use ($pdo, $table, $primary): never {
            $pdo->exec("INSERT INTO `$table` (id, v) VALUES (2, 20)");

            throw $primary;
        };
        $failure = $this->thrownBy(static fn() => $attempt->runWithDecision($pdo, self::disguisedAsCommand($work)));

        self::assertSame($primary, $failure, 'The original Throwable object escapes, not a replacement with the same message.');
        self::assertSame([
            'ownership' => 'HOST_SAVEPOINT',
            'operationOutcome' => 'LOCAL_UNDONE',
            'transactionOutcome' => 'NOT_OWNED_PENDING',
            'connectionObservation' => 'ACTIVE_OBSERVED',
            'hostAction' => 'NONE',
            'failureStage' => 'CALLBACK',
            'cleanupStatus' => 'CONFIRMED',
        ] + array_slice(self::NO_FAILURE, 2), $this->receipt($attempt));
        self::assertTrue($pdo->inTransaction());
        self::assertSame([10], $this->values($pdo, $table), 'Only the operation was undone.');
        self::assertTrue($pdo->commit());
        self::assertSame([10], $this->values($observer, $table));
    }

    /** @return iterable<string, array{bool}> */
    public static function scopes(): iterable
    {
        yield 'owned' => [true];
        yield 'host savepoint' => [false];
    }

    /**
     * The static contract forbids a callback that returns anything but a command, so the
     * runtime refusal of such a callback is exercised through this one deliberate disguise.
     *
     * @return callable(): TransactionDecisionCommand<null>
     */
    private static function disguisedAsCommand(callable $work): callable
    {
        /** @var callable(): TransactionDecisionCommand<null> $work */
        return $work;
    }

    #[DataProvider('scopes')]
    public function testRunWithDecisionRejectsAValueThatIsNotACommand(bool $owned): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        if (! $owned) {
            self::assertTrue($pdo->beginTransaction());
        }
        $attempt = new PdoOneShotTransactionAttempt();

        try {
            $notACommand = static function () use ($pdo, $table): bool {
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");

                return true;
            };
            $failure = $this->thrownBy(static fn() => $attempt->runWithDecision($pdo, self::disguisedAsCommand($notACommand)));

            self::assertInstanceOf(TransactionExecutionException::class, $failure);
            self::assertSame([
                'ownership' => $owned ? 'OWNED' : 'HOST_SAVEPOINT',
                'operationOutcome' => $owned ? 'ROLLED_BACK' : 'LOCAL_UNDONE',
                'transactionOutcome' => $owned ? 'ROLLED_BACK' : 'NOT_OWNED_PENDING',
                'connectionObservation' => $owned ? 'IDLE_OBSERVED' : 'ACTIVE_OBSERVED',
                'hostAction' => 'NONE',
                'failureStage' => 'DECISION',
                'cleanupStatus' => 'CONFIRMED',
            ] + array_slice(self::NO_FAILURE, 2), $this->receipt($attempt));
            self::assertSame([], $this->values($pdo, $table), 'Nothing remains of the work.');
            self::assertSame(! $owned, $pdo->inTransaction());
        } finally {
            if (! $owned) {
                $pdo->rollBack();
            }
        }
    }

    /**
     * Reentry from the running callback and a later repeat are library-created
     * lifecycle refusals, as is serialization. Cloning is rejected by the engine
     * with an Error, not by the library. This case observes that the work ran
     * once, the exception types and an unchanged receipt; it does not count
     * driver round trips.
     */
    public function testReentryRepeatAndSerializationAreMaatifyLifecycleRefusalsWhileCloneIsAnEngineError(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $attempt = new PdoOneShotTransactionAttempt();
        $reentry = null;
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $attempt->run($pdo, function () use ($attempt, $pdo, $table, &$reentry): void {
                self::assertNull($attempt->settlement(), 'The receipt is null while the attempt runs.');
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
                $reentry = $this->thrownBy(static fn() => $attempt->runWithDecision($pdo, static fn(): TransactionDecisionCommand => TransactionDecisionCommand::apply()));
                $attempt->__construct();
            });
            $receipt = $attempt->settlement();
            $repeat = $this->thrownBy(static fn() => $attempt->run($pdo, static fn(): int => 1));
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }

        foreach ([$reentry, $repeat] as $refusal) {
            self::assertInstanceOf(TransactionLifecycleException::class, $refusal);
            self::assertFalse(self::derives(get_class($refusal), LogicException::class));
            foreach ($refusal->getTrace() as $frame) {
                foreach ((array) ($frame['args'] ?? []) as $argument) {
                    self::assertNotInstanceOf(PDO::class, $argument, 'No library frame of a refusal carries the driver.');
                }
            }
        }
        self::assertSame($receipt, $attempt->settlement(), 'A refused call never overwrites the terminal receipt.');
        self::assertSame('COMMITTED', $this->receipt($attempt)['operationOutcome']);
        self::assertSame([10], $this->values($observer, $table), 'The work ran once.');
        self::assertInstanceOf(TransactionLifecycleException::class, $this->thrownBy(static fn() => serialize($attempt)));
        self::assertInstanceOf(Error::class, $this->thrownBy(static fn() => clone($attempt)));
    }

    /** @return array<string, mixed> */
    private function receipt(PdoOneShotTransactionAttempt $attempt): array
    {
        $settlement = $attempt->settlement();
        self::assertNotNull($settlement);

        return $settlement->jsonSerialize();
    }

    private static function derives(string $class, string $parent): bool
    {
        return is_a($class, $parent, true);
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
