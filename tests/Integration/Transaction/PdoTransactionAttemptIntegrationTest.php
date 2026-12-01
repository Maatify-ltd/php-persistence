<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use Error;
use Fiber;
use LogicException;
use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Tests\Integration\Support\PartnerProcess;
use Maatify\PhpPersistence\Tests\Support\Pagination\PageReadSelectiveCloseStatement;
use Maatify\PhpPersistence\Transaction\Command\TransactionDecisionCommand;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SensitiveParameterValue;
use stdClass;
use Throwable;

/**
 * Real-database evidence for the WU-W transaction attempt (R4 of #121).
 * Lost replies, withheld replies and the command ledger use the test relay,
 * so the attempt always runs on an exact native PDO.
 */
final class PdoTransactionAttemptIntegrationTest extends IntegrationTestCase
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

    private const OWNED_COMMITTED = [
        'ownership' => 'OWNED',
        'operationOutcome' => 'COMMITTED',
        'transactionOutcome' => 'COMMITTED',
        'connectionObservation' => 'IDLE_OBSERVED',
        'hostAction' => 'NONE',
    ] + self::NO_FAILURE;

    /** @var list<PartnerProcess> */
    private array $relays = [];

    protected function tearDown(): void
    {
        foreach ($this->relays as $relay) {
            $relay->stop();
        }
        $this->relays = [];
        parent::tearDown();
    }

    /** @return iterable<string, array{mixed}> */
    public static function payloads(): iterable
    {
        yield 'integer' => [7];
        yield 'false' => [false];
        yield 'null' => [null];
        yield 'object' => [new stdClass()];
        yield 'decision command is an ordinary payload' => [TransactionDecisionCommand::discard('kept')];
    }

    /** Simple run commits and returns every callback value unchanged, including a command object. */
    #[DataProvider('payloads')]
    public function testOwnedRunCommitsAndReturnsEveryPayloadUnchanged(mixed $payload): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $session = $this->scalar($pdo, 'SELECT CONNECTION_ID()');
        $attempt = new PdoTransactionAttempt();

        $result = $attempt->run($pdo, static function () use ($pdo, $table, $payload): mixed {
            $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");

            return $payload;
        });

        self::assertSame($payload, $result);
        self::assertSame(self::OWNED_COMMITTED, $this->receipt($attempt));
        self::assertSame([10], $this->values($observer, $table));
        self::assertFalse($pdo->inTransaction());
        self::assertSame($session, $this->scalar($pdo, 'SELECT CONNECTION_ID()'));
    }

    /** @return iterable<string, array{int}> */
    public static function completionTypes(): iterable
    {
        yield 'NO_CHAIN' => [0];
        yield 'CHAIN' => [1];
        yield 'RELEASE' => [2];
    }

    /** The owned end never chains a transaction or releases the session, and the setting stays the Host's. */
    #[DataProvider('completionTypes')]
    public function testOwnedEndKeepsTheSameIdleSessionUnderEveryCompletionType(int $completionType): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $session = $this->scalar($pdo, 'SELECT CONNECTION_ID()');
        $pdo->exec('SET SESSION completion_type = ' . $completionType);

        try {
            foreach ([TransactionDecisionCommand::apply(1), TransactionDecisionCommand::discard(2)] as $id => $command) {
                $attempt = new PdoTransactionAttempt();
                self::assertSame($command->payload, $attempt->runWithDecision($pdo, static function () use ($pdo, $table, $id, $command): TransactionDecisionCommand {
                    $pdo->exec("INSERT INTO `$table` (id, v) VALUES ($id, 1)");

                    return $command;
                }));
                self::assertFalse($pdo->inTransaction());
                self::assertSame($session, $this->scalar($pdo, 'SELECT CONNECTION_ID()'), 'The explicit end must not release the session.');
            }
            self::assertSame([1], $this->values($observer, $table), 'Apply committed; discard rolled back.');
            self::assertSame(['NO_CHAIN', 'CHAIN', 'RELEASE'][$completionType], $this->scalar($pdo, 'SELECT @@SESSION.completion_type'));
        } finally {
            $pdo->exec('SET SESSION completion_type = 0');
        }
    }

    public function testOwnedDiscardRollsBackAndReturnsThePayload(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $attempt = new PdoTransactionAttempt();
        $payload = new stdClass();

        $result = $attempt->runWithDecision($pdo, static function () use ($pdo, $table, $payload): TransactionDecisionCommand {
            $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");

            return TransactionDecisionCommand::discard($payload);
        });

        self::assertSame($payload, $result);
        self::assertSame(array_replace(self::OWNED_COMMITTED, ['operationOutcome' => 'ROLLED_BACK', 'transactionOutcome' => 'ROLLED_BACK']), $this->receipt($attempt));
        self::assertSame([], $this->values($observer, $table));
    }

    /**
     * Duplicate key found while writing: a row with the key already existed
     * when the attempt began. The callback's duplicate-key error escapes
     * unchanged, and the owned transaction is rolled back and confirmed. The
     * interleaved check-then-insert race is the next test.
     */
    public function testOwnedCallbackFailureRollsBackAndKeepsTheOriginalThrowable(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $observer->exec("INSERT INTO `$table` (id, v) VALUES (1, 99)");
        $pdo = $this->connect();
        $attempt = new PdoTransactionAttempt();

        $failure = $this->thrownBy(static fn() => $attempt->run($pdo, static function () use ($pdo, $table): void {
            $pdo->exec("INSERT INTO `$table` (id, v) VALUES (2, 20)");
            $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
        }));

        self::assertInstanceOf(PDOException::class, $failure);
        self::assertSame(['23000', 1062], [$failure->errorInfo[0] ?? null, $failure->errorInfo[1] ?? null]);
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
        self::assertSame([99], $this->values($observer, $table), 'The partial write was rolled back.');
        self::assertFalse($pdo->inTransaction());
    }

    /** @return iterable<string, array{string}> */
    public static function raceIsolationLevels(): iterable
    {
        yield 'READ COMMITTED' => ['READ COMMITTED'];
        yield 'REPEATABLE READ' => ['REPEATABLE READ'];
    }

    /**
     * Idempotency race, deterministic interleaving: the attempt observes the key
     * absent, an independent session inserts and commits it, and only then does the
     * attempt insert. The genuine engine error is the same object the callback
     * caught, the earlier transactional write is gone, the contender's row is
     * untouched and the callback is not replayed. Under READ COMMITTED every engine
     * reports the duplicate key (23000/1062) and the attempt rolls back and confirms.
     * Under REPEATABLE READ, MariaDB 11.6.2 and later (snapshot isolation by default)
     * reports a write over a row committed after the snapshot as HY000/1020 and ends
     * the transaction itself; the attempt then records the transaction as LOST and
     * stops the connection rather than claiming a rollback it did not perform.
     */
    #[DataProvider('raceIsolationLevels')]
    public function testOwnedCheckThenInsertRaceKeepsTheOriginalEngineThrowable(string $isolation): void
    {
        $contender = $this->connect();
        $table = $this->createTable($contender);
        $pdo = $this->connect();
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $isolation);
        $attempt = new PdoTransactionAttempt();
        $calls = 0;
        $caught = null;

        $failure = $this->thrownBy(static function () use ($attempt, $pdo, $contender, $table, &$calls, &$caught): void {
            $attempt->run($pdo, static function () use ($pdo, $contender, $table, &$calls, &$caught): void {
                ++$calls;
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (2, 20)");
                $check = $pdo->query("SELECT COUNT(*) FROM `$table` WHERE id = 1");
                self::assertInstanceOf(PDOStatement::class, $check);
                self::assertSame('0', (string) $check->fetchColumn(), 'The key is observed absent inside the live attempt.');
                $check->closeCursor();

                $contender->exec("INSERT INTO `$table` (id, v) VALUES (1, 99)");

                try {
                    $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
                } catch (PDOException $duplicate) {
                    $caught = $duplicate;

                    throw $duplicate;
                }
            });
        });

        self::assertSame(1, $calls, 'The callback is never replayed.');
        self::assertInstanceOf(PDOException::class, $caught);
        self::assertInstanceOf(PDOException::class, $failure);
        self::assertSame($failure, $caught, 'The exact PDOException the callback caught escapes.');
        $state = $failure->errorInfo[0] ?? null;
        $code = $failure->errorInfo[1] ?? null;
        if ($isolation === 'READ COMMITTED') {
            self::assertSame(['23000', 1062], [$state, $code]);
        }
        $failureFacts = ['failureSqlState' => $state, 'failureDriverCode' => $code];
        if ($code === 1062) {
            self::assertSame('23000', $state);
            self::assertSame([
                'ownership' => 'OWNED',
                'operationOutcome' => 'ROLLED_BACK',
                'transactionOutcome' => 'ROLLED_BACK',
                'connectionObservation' => 'IDLE_OBSERVED',
                'hostAction' => 'NONE',
                'failureStage' => 'CALLBACK',
                'cleanupStatus' => 'CONFIRMED',
            ] + $failureFacts + array_slice(self::NO_FAILURE, 4), $this->receipt($attempt));
        } else {
            self::assertSame(['HY000', 1020], [$state, $code], 'The only other engine form of this race.');
            self::assertSame([
                'ownership' => 'OWNED',
                'operationOutcome' => 'UNKNOWN',
                'transactionOutcome' => 'LOST',
                'connectionObservation' => 'IDLE_OBSERVED',
                'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
                'failureStage' => 'CALLBACK',
                'cleanupStatus' => 'UNCONFIRMED',
            ] + $failureFacts + ['cleanupFailureStage' => 'CONFIRM_BEFORE_END', 'cleanupSqlState' => null, 'cleanupDriverCode' => null], $this->receipt($attempt));
        }
        self::assertSame([99], $this->values($contender, $table), 'Only the contender row remains; the earlier write is gone.');
        self::assertFalse($pdo->inTransaction());
    }

    /** @return iterable<string, array{bool}> */
    public static function scopes(): iterable
    {
        yield 'owned' => [true];
        yield 'Host savepoint' => [false];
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

    /** runWithDecision requires an explicit command: anything else is a failure and nothing is committed. */
    #[DataProvider('scopes')]
    public function testRunWithDecisionRejectsAValueThatIsNotACommand(bool $owned): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        if (! $owned) {
            self::assertTrue($pdo->beginTransaction());
        }
        $attempt = new PdoTransactionAttempt();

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
            self::assertSame([], $this->values($pdo, $table), 'Nothing remains of the work, even inside the Host transaction.');
            self::assertSame(! $owned, $pdo->inTransaction());
        } finally {
            if (! $owned) {
                $pdo->rollBack();
            }
        }
    }

    /** Inside a Host transaction, apply keeps the work pending for the Host, which owns the final outcome. */
    public function testHostSavepointApplyKeepsTheWorkPendingForTheHost(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        self::assertTrue($pdo->beginTransaction());
        $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
        $attempt = new PdoTransactionAttempt();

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
        self::assertSame([], $this->values($observer, $table), 'Nothing is visible before the Host commits.');
        self::assertTrue($pdo->commit());
        self::assertSame([10, 20], $this->values($observer, $table));
    }

    /** @return iterable<string, array{bool}> */
    public static function hostUndos(): iterable
    {
        yield 'discard' => [true];
        yield 'callback failure' => [false];
    }

    /** A local undo removes only this operation's work; earlier Host writes survive. */
    #[DataProvider('hostUndos')]
    public function testHostSavepointUndoKeepsEarlierHostWrites(bool $discard): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        self::assertTrue($pdo->beginTransaction());
        $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
        $attempt = new PdoTransactionAttempt();
        $primary = new RuntimeException('operation rejected');

        $outcome = $this->thrownBy(static function () use ($attempt, $pdo, $table, $discard, $primary): never {
            $attempt->runWithDecision($pdo, static function () use ($pdo, $table, $discard, $primary): TransactionDecisionCommand {
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (2, 20)");
                if (! $discard) {
                    throw $primary;
                }

                return TransactionDecisionCommand::discard('undone');
            });

            throw new RuntimeException('returned normally');
        });

        if ($discard) {
            self::assertSame('returned normally', $outcome->getMessage());
        } else {
            self::assertSame($primary, $outcome);
        }
        self::assertSame([
            'ownership' => 'HOST_SAVEPOINT',
            'operationOutcome' => 'LOCAL_UNDONE',
            'transactionOutcome' => 'NOT_OWNED_PENDING',
            'connectionObservation' => 'ACTIVE_OBSERVED',
            'hostAction' => 'NONE',
            'failureStage' => $discard ? null : 'CALLBACK',
            'cleanupStatus' => $discard ? 'NOT_NEEDED' : 'CONFIRMED',
        ] + array_slice(self::NO_FAILURE, 2), $this->receipt($attempt));
        self::assertTrue($pdo->inTransaction());
        self::assertSame([10], $this->values($pdo, $table), 'Only the operation was undone.');
        self::assertTrue($pdo->commit());
        self::assertSame([10], $this->values($observer, $table));
    }

    /** An idle session with server autocommit off is refused before any control, and the callback never runs. */
    public function testIdleSessionWithAutocommitOffIsRefusedBeforeControl(): void
    {
        $pdo = $this->connect();
        $pdo->exec('SET SESSION autocommit = 0');
        $attempt = new PdoTransactionAttempt();
        $called = false;

        try {
            $failure = $this->thrownBy(static function () use ($attempt, $pdo, &$called): void {
                $attempt->run($pdo, static function () use (&$called): void {
                    $called = true;
                });
            });

            self::assertInstanceOf(InvalidTransactionConfigurationException::class, $failure);
            self::assertFalse($called);
            self::assertSame([
                'ownership' => 'NOT_ADMITTED',
                'operationOutcome' => 'NOT_RUN',
                'transactionOutcome' => 'NOT_STARTED',
                'connectionObservation' => 'IDLE_OBSERVED',
                'hostAction' => 'NONE',
                'failureStage' => 'PREFLIGHT',
            ] + array_slice(self::NO_FAILURE, 1), $this->receipt($attempt));
            self::assertFalse($pdo->inTransaction());
        } finally {
            $pdo->exec('SET SESSION autocommit = 1');
        }
    }

    /** @return iterable<string, array{array<int, mixed>}> */
    public static function ineligibleNativeAttributes(): iterable
    {
        yield 'persistent connection' => [[PDO::ATTR_PERSISTENT => true]];
        yield 'silent error mode' => [[PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]];
        yield 'warning error mode' => [[PDO::ATTR_ERRMODE => PDO::ERRMODE_WARNING]];
        yield 'custom statement class' => [[PDO::ATTR_STATEMENT_CLASS => [PageReadSelectiveCloseStatement::class]]];
    }

    /**
     * Each locally ineligible native PDO is refused before any SQL: the
     * session Questions counter moves only for the test's own probe.
     *
     * @param array<int, mixed> $attributes
     */
    #[DataProvider('ineligibleNativeAttributes')]
    public function testIneligibleNativeAttributeIsRefusedBeforeAnySql(array $attributes): void
    {
        PageReadSelectiveCloseStatement::reset('', false);
        $pdo = $this->nativeConnection($attributes);
        $before = $this->questions($pdo);
        $attempt = new PdoTransactionAttempt();
        $called = false;

        $failure = $this->thrownBy(static function () use ($attempt, $pdo, &$called): void {
            $attempt->run($pdo, static function () use (&$called): void {
                $called = true;
            });
        });

        self::assertSame(1, $this->questions($pdo) - $before, 'Only the probe itself reached the server.');
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, $failure);
        self::assertFalse($called);
        self::assertSame([
            'ownership' => 'NOT_ADMITTED',
            'operationOutcome' => 'NOT_RUN',
            'transactionOutcome' => 'NOT_STARTED',
            'connectionObservation' => 'NOT_OBSERVED',
            'hostAction' => 'NONE',
            'failureStage' => 'ADMISSION',
        ] + array_slice(self::NO_FAILURE, 1), $this->receipt($attempt));
    }

    public function testPdoConnectMysqlSubclassIsAdmitted(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = PDO::connect($this->dsn(), self::setting('USER'), self::setting('PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame(\Pdo\Mysql::class, $pdo::class);
        $attempt = new PdoTransactionAttempt();

        $attempt->run($pdo, static fn(): int|false => $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)"));

        self::assertSame(self::OWNED_COMMITTED, $this->receipt($attempt));
        self::assertSame([10], $this->values($observer, $table));
    }

    /**
     * A callback that commits the owned transaction itself breaks the Host
     * contract. The attempt sees the same idle session, records LOST and
     * sends no end of its own.
     */
    public function testCallbackThatEndsTheOwnedTransactionIsRecordedAsLost(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $attempt = new PdoTransactionAttempt();

        $failure = $this->thrownBy(static fn() => $attempt->run($pdo, static function () use ($pdo, $table): void {
            $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
            $pdo->exec('COMMIT');
        }));

        self::assertInstanceOf(TransactionExecutionException::class, $failure);
        self::assertSame([
            'ownership' => 'OWNED',
            'operationOutcome' => 'UNKNOWN',
            'transactionOutcome' => 'LOST',
            'connectionObservation' => 'IDLE_OBSERVED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => 'CONFIRM_BEFORE_END',
        ] + array_slice(self::NO_FAILURE, 1), $this->receipt($attempt));
        self::assertSame([10], $this->values($observer, $table), 'The callback committed; the attempt claims nothing about it.');
    }

    /**
     * The callback committed and started a new transaction: the session is
     * active again, but the witness savepoint is gone, so no end is sent.
     */
    public function testReplacedOwnedTransactionLosesTheWitnessAndSendsNoEnd(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $attempt = new PdoTransactionAttempt();

        try {
            $failure = $this->thrownBy(static fn() => $attempt->run($pdo, static function () use ($pdo, $table): void {
                $pdo->exec('COMMIT');
                $pdo->exec('START TRANSACTION');
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
            }));

            self::assertInstanceOf(PDOException::class, $failure);
            self::assertSame(1305, $failure->errorInfo[1] ?? null, 'The witness savepoint does not exist.');
            self::assertSame([
                'ownership' => 'OWNED',
                'operationOutcome' => 'UNKNOWN',
                'transactionOutcome' => 'UNKNOWN',
                'connectionObservation' => 'UNCONFIRMED',
                'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
                'failureStage' => 'WITNESS_RELEASE',
                'cleanupStatus' => 'UNCONFIRMED',
                'failureSqlState' => $failure->errorInfo[0] ?? null,
                'failureDriverCode' => 1305,
            ] + array_slice(self::NO_FAILURE, 4), $this->receipt($attempt));
            self::assertTrue($pdo->inTransaction(), 'No end statement was sent for the replaced transaction.');
            self::assertSame([], $this->values($observer, $table));
        } finally {
            $pdo->exec('ROLLBACK');
        }
    }

    /** The Host transaction ended inside the callback: the release fails and the same idle session gives RESOLVE_HOST_SCOPE. */
    public function testHostTransactionEndedInsideTheCallbackResolvesTheHostScope(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        self::assertTrue($pdo->beginTransaction());
        $attempt = new PdoTransactionAttempt();

        $failure = $this->thrownBy(static fn() => $attempt->run($pdo, static function () use ($pdo, $table): void {
            $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
            $pdo->exec('COMMIT');
        }));

        self::assertInstanceOf(PDOException::class, $failure);
        self::assertSame(1305, $failure->errorInfo[1] ?? null);
        self::assertSame([
            'ownership' => 'HOST_SAVEPOINT',
            'operationOutcome' => 'UNKNOWN',
            'transactionOutcome' => 'LOST',
            'connectionObservation' => 'IDLE_OBSERVED',
            'hostAction' => 'RESOLVE_HOST_SCOPE',
            'failureStage' => 'RELEASE_SAVEPOINT',
            'cleanupStatus' => 'UNCONFIRMED',
            'failureSqlState' => $failure->errorInfo[0] ?? null,
            'failureDriverCode' => 1305,
        ] + array_slice(self::NO_FAILURE, 4), $this->receipt($attempt));
        self::assertFalse($pdo->inTransaction());
    }

    /**
     * The Host path sends only savepoint control and table-free probes: never
     * BEGIN, COMMIT or ROLLBACK of the Host transaction. The Host's own
     * control commands in the same ledger are the negative control.
     */
    public function testHostPathSendsNoOuterTransactionControl(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $relay = $this->relay('UPDATE', 'ledger');
        $pdo = $this->relayed($relay);
        $pdo->exec('START TRANSACTION');
        $pdo->query("SELECT 'attempt-begin'");
        $attempt = new PdoTransactionAttempt();

        $attempt->runWithDecision($pdo, static function () use ($pdo, $table): TransactionDecisionCommand {
            $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");

            return TransactionDecisionCommand::discard();
        });
        $pdo->query("SELECT 'attempt-end'");
        $pdo->exec('ROLLBACK');

        $ledger = $this->ledgerBetween($relay, "SELECT 'attempt-begin'", "SELECT 'attempt-end'");
        $control = array_values(array_filter($ledger['during'], static fn(string $line): bool => preg_match('/\ACOMMAND (START|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE|SET|XA)\b/', $line) === 1));
        self::assertCount(3, $control);
        self::assertMatchesRegularExpression('/\ACOMMAND SAVEPOINT maatify_persistence_sp_[0-9a-f]{32}\z/', $control[0]);
        self::assertMatchesRegularExpression('/\ACOMMAND ROLLBACK TO SAVEPOINT maatify_persistence_sp_[0-9a-f]{32}\z/', $control[1]);
        self::assertMatchesRegularExpression('/\ACOMMAND RELEASE SAVEPOINT maatify_persistence_sp_[0-9a-f]{32}\z/', $control[2]);
        self::assertContains('COMMAND START TRANSACTION', $ledger['before'], 'Negative control: the ledger records the Host control.');
    }

    /** @return iterable<string, array{string, string, bool, string, string, string, string}> */
    public static function lostOwnedControlReplies(): iterable
    {
        $begin = 'START TRANSACTION READ WRITE';
        $commit = 'COMMIT AND NO CHAIN NO RELEASE';
        // target, relay stage, decision apply, failure stage, operation, transaction, cleanup
        yield 'BEGIN not forwarded' => [$begin, 'before', true, 'BEGIN', 'NOT_RUN', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'BEGIN executed, reply lost' => [$begin, 'after', true, 'BEGIN', 'NOT_RUN', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'BEGIN acknowledged, confirmation lost' => [$begin, 'after-ack', true, 'CONFIRM_START', 'NOT_RUN', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'witness SAVEPOINT not forwarded' => ['SAVEPOINT', 'before', true, 'OPEN_SAVEPOINT', 'NOT_RUN', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'witness RELEASE reply lost' => ['RELEASE SAVEPOINT', 'after', true, 'WITNESS_RELEASE', 'UNKNOWN', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'COMMIT not forwarded' => [$commit, 'before', true, 'COMMIT', 'UNKNOWN', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'COMMIT executed, reply lost' => [$commit, 'after', true, 'COMMIT', 'UNKNOWN', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'COMMIT acknowledged, post-check lost' => [$commit, 'after-ack', true, 'CONFIRM_AFTER_END', 'COMMITTED', 'COMMITTED', 'NOT_NEEDED'];
        yield 'discard ROLLBACK not forwarded' => ['ROLLBACK AND NO CHAIN NO RELEASE', 'before', false, 'ROLLBACK', 'UNKNOWN', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'discard ROLLBACK reply lost' => ['ROLLBACK AND NO CHAIN NO RELEASE', 'after', false, 'ROLLBACK', 'UNKNOWN', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'discard ROLLBACK acknowledged, post-check lost' => ['ROLLBACK AND NO CHAIN NO RELEASE', 'after-ack', false, 'CONFIRM_AFTER_END', 'ROLLED_BACK', 'ROLLED_BACK', 'NOT_NEEDED'];
    }

    /** No normal result, no blind end and no retry after a lost control reply. Acknowledged ends are kept. */
    #[DataProvider('lostOwnedControlReplies')]
    public function testLostOwnedControlReplyNeverReturnsNormally(string $target, string $stage, bool $apply, string $failureStage, string $operation, string $transaction, string $cleanup): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $relay = $this->relay($target, $stage);
        $pdo = $this->relayed($relay);
        $attempt = new PdoTransactionAttempt();
        $calls = 0;

        $failure = $this->thrownBy(static function () use ($attempt, $pdo, $table, $apply, &$calls): void {
            $attempt->runWithDecision($pdo, static function () use ($pdo, $table, $apply, &$calls): TransactionDecisionCommand {
                ++$calls;
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");

                return $apply ? TransactionDecisionCommand::apply() : TransactionDecisionCommand::discard();
            });
        });

        self::assertInstanceOf(PDOException::class, $failure, 'The driver failure escapes unchanged.');
        $code = $failure->errorInfo[1] ?? null;
        self::assertContains($code, [2006, 2013]);
        self::assertSame($operation === 'NOT_RUN' ? 0 : 1, $calls, 'The callback runs at most once.');
        self::assertSame([
            'ownership' => 'OWNED',
            'operationOutcome' => $operation,
            'transactionOutcome' => $transaction,
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => $failureStage,
            'cleanupStatus' => $cleanup,
            'failureSqlState' => 'HY000',
            'failureDriverCode' => $code,
        ] + array_slice(self::NO_FAILURE, 4), $this->receipt($attempt));
        self::assertSame(
            ['before' => 'COMMAND NOT FORWARDED', 'after' => 'SERVER OK WITHHELD', 'after-ack' => 'SERVER OK FORWARDED'][$stage],
            $relay->readLine(12.0),
            'The relay acted exactly at the requested phase.',
        );
        $expected = $transaction === 'COMMITTED' ? [10] : ($stage === 'after' && $target === 'COMMIT AND NO CHAIN NO RELEASE' ? null : []);
        if ($expected !== null) {
            self::assertSame($expected, $this->values($observer, $table));
        }
    }

    /** @return iterable<string, array{string, string, bool, string, string}> */
    public static function lostHostControlReplies(): iterable
    {
        // target, relay stage, decision apply, failure stage, operation
        yield 'SAVEPOINT not forwarded' => ['SAVEPOINT', 'before', true, 'OPEN_SAVEPOINT', 'NOT_RUN'];
        yield 'SAVEPOINT executed, reply lost' => ['SAVEPOINT', 'after', true, 'OPEN_SAVEPOINT', 'NOT_RUN'];
        yield 'RELEASE executed, reply lost' => ['RELEASE SAVEPOINT', 'after', true, 'RELEASE_SAVEPOINT', 'UNKNOWN'];
        yield 'ROLLBACK TO not forwarded' => ['ROLLBACK TO SAVEPOINT', 'before', false, 'ROLLBACK_TO_SAVEPOINT', 'UNKNOWN'];
        yield 'ROLLBACK TO acknowledged, RELEASE lost' => ['ROLLBACK TO SAVEPOINT', 'after-ack', false, 'RELEASE_SAVEPOINT', 'LOCAL_UNDONE'];
    }

    /** A lost Host savepoint reply stops the connection: the attempt never ends or retries the Host scope. */
    #[DataProvider('lostHostControlReplies')]
    public function testLostHostControlReplyStopsTheConnection(string $target, string $stage, bool $apply, string $failureStage, string $operation): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $relay = $this->relay($target, $stage);
        $pdo = $this->relayed($relay);
        $pdo->exec('START TRANSACTION');
        $attempt = new PdoTransactionAttempt();
        $calls = 0;

        $failure = $this->thrownBy(static function () use ($attempt, $pdo, $table, $apply, &$calls): void {
            $attempt->runWithDecision($pdo, static function () use ($pdo, $table, $apply, &$calls): TransactionDecisionCommand {
                ++$calls;
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");

                return $apply ? TransactionDecisionCommand::apply() : TransactionDecisionCommand::discard();
            });
        });

        self::assertInstanceOf(PDOException::class, $failure);
        self::assertContains($failure->errorInfo[1] ?? null, [2006, 2013]);
        self::assertSame($operation === 'NOT_RUN' ? 0 : 1, $calls);
        self::assertSame([
            'ownership' => 'HOST_SAVEPOINT',
            'operationOutcome' => $operation,
            'transactionOutcome' => 'UNKNOWN',
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => $failureStage,
            'cleanupStatus' => 'UNCONFIRMED',
            'failureSqlState' => 'HY000',
            'failureDriverCode' => $failure->errorInfo[1] ?? null,
        ] + array_slice(self::NO_FAILURE, 4), $this->receipt($attempt));
        self::assertSame(
            ['before' => 'COMMAND NOT FORWARDED', 'after' => 'SERVER OK WITHHELD', 'after-ack' => 'SERVER OK FORWARDED'][$stage],
            $relay->readLine(12.0),
        );
        self::assertSame([], $this->values($observer, $table), 'The Host transaction never committed.');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function withheldControlReplies(): iterable
    {
        yield 'owned BEGIN acknowledged and withheld' => ['START TRANSACTION READ WRITE', true];
        yield 'owned witness SAVEPOINT acknowledged and withheld' => ['SAVEPOINT', true];
        yield 'Host SAVEPOINT acknowledged and withheld' => ['SAVEPOINT', false];
    }

    /**
     * Controlled live-session seam: the server runs BEGIN or SAVEPOINT,
     * acknowledges it with a real OK and stays connected, but that OK is
     * withheld until the client gives up. The callback never runs and the
     * attempt dispatches nothing more: no retry, no end and no fallback.
     */
    #[DataProvider('withheldControlReplies')]
    public function testUnacknowledgedControlOnARetainedServerSessionSendsNothingMore(string $target, bool $owned): void
    {
        $relay = $this->relay($target, 'withhold-reply');
        $attempt = new PdoTransactionAttempt();
        $called = false;
        $previous = ini_get('mysqlnd.net_read_timeout');
        ini_set('mysqlnd.net_read_timeout', '2');
        try {
            $pdo = $this->relayed($relay);
            $session = $this->scalar($pdo, 'SELECT CONNECTION_ID()');
            if (! $owned) {
                $pdo->exec('START TRANSACTION');
            }
            $failure = $this->thrownBy(static function () use ($attempt, $pdo, &$called): void {
                $attempt->run($pdo, static function () use (&$called): void {
                    $called = true;
                });
            });
        } finally {
            ini_set('mysqlnd.net_read_timeout', $previous === false ? '86400' : $previous);
        }

        self::assertInstanceOf(PDOException::class, $failure);
        self::assertFalse($called);
        $receipt = $this->receipt($attempt);
        self::assertSame([
            'ownership' => $owned ? 'OWNED' : 'HOST_SAVEPOINT',
            'operationOutcome' => 'NOT_RUN',
            'transactionOutcome' => 'UNKNOWN',
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => $target === 'SAVEPOINT' ? 'OPEN_SAVEPOINT' : 'BEGIN',
            'cleanupStatus' => 'UNCONFIRMED',
        ], array_slice($receipt, 0, 7));
        $lines = [];
        while (($line = $relay->readLine(12.0)) !== 'SERVER OK WITHHELD') {
            $lines[] = $line;
        }
        self::assertMatchesRegularExpression('/\ACOMMAND ' . ($target === 'SAVEPOINT' ? 'SAVEPOINT maatify_persistence_sp_[0-9a-f]{32}' : preg_quote($target, '/')) . '\z/', (string) end($lines));
        self::assertSame(1, (int) $this->scalar($this->connect(), "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = $session"), 'The server session is still alive.');
        $relay->writeLine('RELEASE');
        $later = [];
        while (($line = $relay->readLine(12.0)) !== 'SERVER SESSION RELEASED') {
            if ($line !== 'COMMAND #01' && $line !== 'CLIENT CLOSED') {
                $later[] = $line;
            }
        }
        self::assertSame([], $later, 'No command, retry or end followed the unacknowledged control.');
    }

    /** Exceptions created in the callback and by the driver keep their identity; library frames carry no driver. */
    public function testThrowableIdentityAndLibraryTraceFrames(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $pdo = $this->nativeConnection();
            $created = null;
            $callback = static function () use (&$created): never {
                $created = new RuntimeException('created inside the callback', 0, new LogicException('previous'));

                throw $created;
            };
            foreach (['run', 'runWithDecision'] as $mode) {
                $failure = $this->thrownBy(static fn() => (new PdoTransactionAttempt())->{$mode}($pdo, self::disguisedAsCommand($callback)));
                self::assertSame($created, $failure, $mode);
                self::assertSame([], $this->driverFrames($failure), $mode);
            }

            $hostFailure = $this->thrownBy(function () use ($table): void {
                $host = $this->nativeConnection();
                $host->exec('START TRANSACTION');
                try {
                    (new PdoTransactionAttempt())->run($host, static function () use ($host, $table): void {
                        $host->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
                        $host->exec('COMMIT');
                    });
                } finally {
                    $host->exec('ROLLBACK');
                }
            });
            self::assertInstanceOf(PDOException::class, $hostFailure);
            self::assertSame([], $this->driverFrames($hostFailure));

            $subclass = new class ($this->dsn(), self::setting('USER'), self::setting('PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) extends PDO {};
            $refusal = $this->thrownBy(static fn() => (new PdoTransactionAttempt())->runWithDecision($subclass, static fn(): TransactionDecisionCommand => TransactionDecisionCommand::apply()));
            self::assertInstanceOf(InvalidTransactionConfigurationException::class, $refusal);
            self::assertSame([], $this->driverFrames($refusal));

            $relay = $this->relay('COMMIT AND NO CHAIN NO RELEASE', 'before');
            $relayed = $this->relayed($relay);
            $lost = $this->thrownBy(static fn() => (new PdoTransactionAttempt())->run($relayed, static fn(): int => 1));
            self::assertInstanceOf(PDOException::class, $lost);
            self::assertSame([], $this->driverFrames($lost));
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }
    }

    public function testOneShotLifecycleRejectsReentryRepeatCloneAndSerialization(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $attempt = new PdoTransactionAttempt();
        $reentry = null;
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            self::assertNull($attempt->settlement());
            $attempt->run($pdo, function () use ($attempt, $pdo, $table, &$reentry): void {
                self::assertNull($attempt->settlement(), 'The receipt is null while the attempt runs.');
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
                $reentry = $this->thrownBy(static fn() => $attempt->runWithDecision($pdo, static fn(): TransactionDecisionCommand => TransactionDecisionCommand::apply()));
            });
            $receipt = $attempt->settlement();
            $repeat = $this->thrownBy(static fn() => $attempt->run($pdo, static fn(): int => 1));
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }

        self::assertInstanceOf(LogicException::class, $reentry);
        self::assertSame([], $this->driverFrames($reentry));
        self::assertInstanceOf(LogicException::class, $repeat);
        self::assertSame([], $this->driverFrames($repeat));
        self::assertSame(self::OWNED_COMMITTED, $this->receipt($attempt));
        self::assertSame($receipt, $attempt->settlement(), 'A rejected call never overwrites the terminal receipt.');
        self::assertSame([10], $this->values($observer, $table), 'The work ran once.');
        self::assertInstanceOf(LogicException::class, $this->thrownBy(static fn() => serialize($attempt)));
        self::assertInstanceOf(Error::class, $this->thrownBy(static fn() => clone($attempt)));
    }

    /** A destroyed suspended Fiber leaves a conservative receipt, never a success or an idle claim. */
    public function testDestroyedFiberLeavesAConservativeReceipt(): void
    {
        $observer = $this->connect();
        $pdo = $this->nativeConnection();
        $session = $this->scalar($pdo, 'SELECT CONNECTION_ID()');
        $attempt = new PdoTransactionAttempt();
        $fiber = new Fiber(static fn() => $attempt->run($pdo, static function (): int {
            Fiber::suspend('inside callback');

            return 1;
        }));

        self::assertSame('inside callback', $fiber->start());
        self::assertNull($attempt->settlement());
        unset($fiber);
        gc_collect_cycles();

        $receipt = $this->receipt($attempt);
        self::assertSame([
            'ownership' => 'OWNED',
            'operationOutcome' => 'UNKNOWN',
            'transactionOutcome' => 'UNKNOWN',
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => 'CALLBACK',
            'cleanupStatus' => 'UNCONFIRMED',
        ] + array_slice(self::NO_FAILURE, 2), $receipt);

        // The receipt forbids further SQL on that PDO, so the fixture follows it: the Host retires
        // the connection from another session instead of sending a statement on it.
        $observer->exec('KILL ' . $session);
        unset($pdo);
    }

    /**
     * The callback-failure rollback path never chains a transaction or releases the session either:
     * the original throwable escapes, the same idle session is confirmed and the setting stays the Host's.
     */
    #[DataProvider('completionTypes')]
    public function testOwnedCallbackFailureRollbackKeepsTheSameIdleSessionUnderEveryCompletionType(int $completionType): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $session = $this->scalar($pdo, 'SELECT CONNECTION_ID()');
        $pdo->exec('SET SESSION completion_type = ' . $completionType);
        $primary = new RuntimeException('callback rejected');
        $attempt = new PdoTransactionAttempt();

        try {
            $failure = $this->thrownBy(static fn() => $attempt->run($pdo, static function () use ($pdo, $table, $primary): never {
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");

                throw $primary;
            }));

            self::assertSame($primary, $failure);
            self::assertSame([
                'ownership' => 'OWNED',
                'operationOutcome' => 'ROLLED_BACK',
                'transactionOutcome' => 'ROLLED_BACK',
                'connectionObservation' => 'IDLE_OBSERVED',
                'hostAction' => 'NONE',
                'failureStage' => 'CALLBACK',
                'cleanupStatus' => 'CONFIRMED',
            ] + array_slice(self::NO_FAILURE, 2), $this->receipt($attempt));
            self::assertFalse($pdo->inTransaction());
            self::assertSame($session, $this->scalar($pdo, 'SELECT CONNECTION_ID()'), 'The explicit rollback must not release the session.');
            self::assertSame([], $this->values($observer, $table));
            self::assertSame(['NO_CHAIN', 'CHAIN', 'RELEASE'][$completionType], $this->scalar($pdo, 'SELECT @@SESSION.completion_type'));
        } finally {
            $pdo->exec('SET SESSION completion_type = 0');
        }
    }

    /**
     * The callback fails and the owned ROLLBACK is acknowledged, then the confirming
     * check is lost. The first failure stays the callback's, the acknowledged rollback is
     * kept, the cleanup failure is recorded on its own and nothing is ended twice.
     */
    public function testCallbackFailureThenAcknowledgedOwnedRollbackAndLostPostCheck(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $relay = $this->relay('ROLLBACK AND NO CHAIN NO RELEASE', 'after-ack');
        $pdo = $this->relayed($relay);
        $primary = new RuntimeException('callback rejected');
        $attempt = new PdoTransactionAttempt();
        $calls = 0;

        $failure = $this->thrownBy(static function () use ($attempt, $pdo, $table, $primary, &$calls): void {
            $attempt->run($pdo, static function () use ($pdo, $table, $primary, &$calls): never {
                ++$calls;
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");

                throw $primary;
            });
        });

        self::assertSame($primary, $failure, 'The callback failure is the one that escapes.');
        self::assertSame(1, $calls);
        $receipt = $this->receipt($attempt);
        self::assertSame([
            'ownership' => 'OWNED',
            'operationOutcome' => 'ROLLED_BACK',
            'transactionOutcome' => 'ROLLED_BACK',
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => 'CALLBACK',
            'cleanupStatus' => 'UNCONFIRMED',
            'failureSqlState' => null,
            'failureDriverCode' => null,
            'cleanupFailureStage' => 'CONFIRM_AFTER_END',
            'cleanupSqlState' => 'HY000',
            'cleanupDriverCode' => $receipt['cleanupDriverCode'],
        ], $receipt);
        self::assertContains($receipt['cleanupDriverCode'], [2006, 2013], 'The independent cleanup failure carries its own driver facts.');
        self::assertSame('SERVER OK FORWARDED', $relay->readLine(12.0));
        self::assertSame([], $this->values($observer, $table), 'The acknowledged rollback removed the work.');
    }

    /**
     * Inside a Host transaction the callback fails and the operation-local undo is
     * acknowledged, then RELEASE fails with a real engine error while the same session stays
     * active. The first failure stays the callback's, the acknowledged undo is kept and the
     * Host resolves its own scope; the attempt does not undo or end anything again.
     */
    public function testCallbackFailureThenAcknowledgedLocalUndoAndFailedReleaseOnTheActiveSession(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $relay = PartnerProcess::start([PHP_BINARY, dirname(__DIR__) . '/Support/SnapshotEndResponseProxy.php', 'RELEASE SAVEPOINT', 'ordering-release-error']);
        $this->relays[] = $relay;
        $pdo = $this->relayed($relay);
        self::assertTrue($pdo->beginTransaction());
        $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
        $primary = new RuntimeException('operation rejected');
        $attempt = new PdoTransactionAttempt();

        try {
            $failure = $this->thrownBy(static fn() => $attempt->run($pdo, static function () use ($pdo, $table, $primary): never {
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (2, 20)");

                throw $primary;
            }));

            self::assertSame($primary, $failure);
            self::assertSame('RELEASE REPLACED AFTER UNDO', $relay->readLine(12.0));
            $receipt = $this->receipt($attempt);
            self::assertSame([
                'ownership' => 'HOST_SAVEPOINT',
                'operationOutcome' => 'LOCAL_UNDONE',
                'transactionOutcome' => 'UNKNOWN',
                'connectionObservation' => 'ACTIVE_OBSERVED',
                'hostAction' => 'RESOLVE_HOST_SCOPE',
                'failureStage' => 'CALLBACK',
                'cleanupStatus' => 'UNCONFIRMED',
                'failureSqlState' => null,
                'failureDriverCode' => null,
                'cleanupFailureStage' => 'RELEASE_SAVEPOINT',
                'cleanupSqlState' => '42000',
                'cleanupDriverCode' => 1305,
            ], $receipt);
            self::assertTrue($pdo->inTransaction(), 'The attempt never ends the Host transaction.');
            self::assertSame([10], $this->values($pdo, $table), 'Earlier Host work stays visible to its own session; the receipt keeps the acknowledged undo.');
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    /**
     * A normal apply whose RELEASE fails with a real engine error while the Host session stays
     * active: the work stays where it is, no blind undo follows and the Host resolves its scope.
     */
    public function testHostApplyReleaseFailureOnTheActiveSessionSendsNoBlindUndo(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $relay = PartnerProcess::start([PHP_BINARY, dirname(__DIR__) . '/Support/SnapshotEndResponseProxy.php', 'RELEASE SAVEPOINT', 'ordering-release-error']);
        $this->relays[] = $relay;
        $pdo = $this->relayed($relay);
        self::assertTrue($pdo->beginTransaction());
        $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
        $attempt = new PdoTransactionAttempt();

        try {
            $failure = $this->thrownBy(static fn() => $attempt->runWithDecision($pdo, static function () use ($pdo, $table): TransactionDecisionCommand {
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (2, 20)");

                return TransactionDecisionCommand::apply('applied');
            }));

            self::assertInstanceOf(PDOException::class, $failure);
            self::assertSame(1305, $failure->errorInfo[1] ?? null);
            self::assertSame('RELEASE REPLACED AFTER UNDO', $relay->readLine(12.0));
            $receipt = $this->receipt($attempt);
            self::assertSame([
                'ownership' => 'HOST_SAVEPOINT',
                'operationOutcome' => 'UNKNOWN',
                'transactionOutcome' => 'UNKNOWN',
                'connectionObservation' => 'ACTIVE_OBSERVED',
                'hostAction' => 'RESOLVE_HOST_SCOPE',
                'failureStage' => 'RELEASE_SAVEPOINT',
                'cleanupStatus' => 'UNCONFIRMED',
                'failureSqlState' => '42000',
                'failureDriverCode' => 1305,
                'cleanupFailureStage' => null,
                'cleanupSqlState' => null,
                'cleanupDriverCode' => null,
            ], $receipt);
            self::assertTrue($pdo->inTransaction());
            self::assertSame([10, 20], $this->values($pdo, $table), 'No blind undo: the operation work was neither undone nor released by the attempt.');
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function driverModes(): iterable
    {
        yield 'native prepares, buffered' => [false, true];
        yield 'native prepares, unbuffered' => [false, false];
        yield 'emulated prepares, buffered' => [true, true];
        yield 'emulated prepares, unbuffered' => [true, false];
    }

    /**
     * Every admitted native/emulated and buffered/unbuffered combination settles real prepared work
     * on both paths. The callback prepares, executes, fully reads and releases its cursors, the
     * attributes stay the Host's and the data and receipts are exact.
     */
    #[DataProvider('driverModes')]
    public function testEveryAdmittedDriverModeSettlesPreparedWorkOnBothPaths(bool $emulated, bool $buffered): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->nativeConnection([
            PDO::ATTR_EMULATE_PREPARES => $emulated,
            \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => $buffered,
        ]);
        $work = static function (int $id) use ($pdo, $table): int {
            $insert = $pdo->prepare("INSERT INTO `$table` (id, v) VALUES (?, ?)");
            $insert->execute([$id, $id * 10]);
            $read = $pdo->prepare("SELECT v FROM `$table` WHERE id = ?");
            $read->execute([$id]);
            $value = $read->fetchColumn();
            $read->closeCursor();

            return is_numeric($value) ? (int) $value : -1;
        };

        $owned = new PdoTransactionAttempt();
        self::assertSame(10, $owned->run($pdo, static fn(): int => $work(1)));
        self::assertSame(self::OWNED_COMMITTED, $this->receipt($owned));

        $ownedDiscard = new PdoTransactionAttempt();
        self::assertSame('discarded', $ownedDiscard->runWithDecision($pdo, static function () use ($work): TransactionDecisionCommand {
            $work(2);

            return TransactionDecisionCommand::discard('discarded');
        }));
        self::assertSame(array_replace(self::OWNED_COMMITTED, ['operationOutcome' => 'ROLLED_BACK', 'transactionOutcome' => 'ROLLED_BACK']), $this->receipt($ownedDiscard));

        self::assertTrue($pdo->beginTransaction());
        $pdo->exec("INSERT INTO `$table` (id, v) VALUES (9, 90)");
        $hostApply = new PdoTransactionAttempt();
        self::assertSame(30, $hostApply->run($pdo, static fn(): int => $work(3)));
        $hostDiscard = new PdoTransactionAttempt();
        self::assertSame('undone', $hostDiscard->runWithDecision($pdo, static function () use ($work): TransactionDecisionCommand {
            $work(4);

            return TransactionDecisionCommand::discard('undone');
        }));
        $hostReceipt = [
            'ownership' => 'HOST_SAVEPOINT',
            'operationOutcome' => 'PENDING_HOST',
            'transactionOutcome' => 'NOT_OWNED_PENDING',
            'connectionObservation' => 'ACTIVE_OBSERVED',
            'hostAction' => 'NONE',
        ] + self::NO_FAILURE;
        self::assertSame($hostReceipt, $this->receipt($hostApply));
        self::assertSame(array_replace($hostReceipt, ['operationOutcome' => 'LOCAL_UNDONE']), $this->receipt($hostDiscard));
        self::assertTrue($pdo->commit());

        self::assertSame([10, 30, 90], $this->values($observer, $table), 'Committed, discarded and undone work are exactly the expected rows.');
        self::assertSame($emulated, (bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES), 'The Host attribute is unchanged.');
        self::assertSame($buffered, (bool) $pdo->getAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY), 'The Host attribute is unchanged.');
    }

    /**
     * A callback that leaves an unbuffered cursor open breaks the Host contract: the library is
     * not a cursor manager. The attempt cannot confirm its session, so it never returns normally,
     * never commits and sends no blind end; the driver error escapes unchanged.
     */
    public function testAnOpenUnbufferedCursorIsNeverSettledAsSuccess(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $observer->exec("INSERT INTO `$table` (id, v) VALUES (1, 10), (2, 20)");
        $pdo = $this->nativeConnection([\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => false]);
        $session = $this->scalar($pdo, 'SELECT CONNECTION_ID()');
        $attempt = new PdoTransactionAttempt();
        $cursor = null;
        $returned = false;

        try {
            $failure = $this->thrownBy(static function () use ($attempt, $pdo, $table, &$cursor, &$returned): void {
                $attempt->run($pdo, static function () use ($pdo, $table, &$cursor): void {
                    $pdo->exec("INSERT INTO `$table` (id, v) VALUES (3, 30)");
                    $cursor = $pdo->query("SELECT id FROM `$table` ORDER BY id");
                    self::assertInstanceOf(PDOStatement::class, $cursor);
                    $cursor->fetch();
                });
                $returned = true;
            });

            self::assertFalse($returned, 'The attempt never returns normally over an open cursor.');
            self::assertInstanceOf(PDOException::class, $failure);
            self::assertSame(2014, $failure->errorInfo[1] ?? null, 'The driver refuses the next statement while the cursor is open.');
            self::assertSame([
                'ownership' => 'OWNED',
                'operationOutcome' => 'UNKNOWN',
                'transactionOutcome' => 'UNKNOWN',
                'connectionObservation' => 'UNCONFIRMED',
                'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
                'failureStage' => 'CONFIRM_BEFORE_END',
                'cleanupStatus' => 'UNCONFIRMED',
                'failureSqlState' => 'HY000',
                'failureDriverCode' => 2014,
                'cleanupFailureStage' => null,
                'cleanupSqlState' => null,
                'cleanupDriverCode' => null,
            ], $this->receipt($attempt), 'No end statement was authorized: nothing is claimed committed or rolled back.');
            self::assertSame([10, 20], $this->values($observer, $table), 'Nothing was committed over the open cursor.');
        } finally {
            $observer->exec('KILL ' . $session);
            unset($cursor, $pdo);
        }
    }

    /** @return array<string, mixed> */
    private function receipt(PdoTransactionAttempt $attempt): array
    {
        $settlement = $attempt->settlement();
        self::assertNotNull($settlement);

        return $settlement->jsonSerialize();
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

    private function dsn(): string
    {
        return 'mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE');
    }

    /** @param array<int, mixed> $options */
    private function nativeConnection(array $options = []): PDO
    {
        return new PDO($this->dsn(), self::setting('USER'), self::setting('PASSWORD'), $options + [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 10,
        ]);
    }

    private function questions(PDO $pdo): int
    {
        $statement = $pdo->query("SHOW SESSION STATUS LIKE 'Questions'");
        self::assertInstanceOf(PDOStatement::class, $statement);
        $row = $statement->fetch(PDO::FETCH_NUM);
        $statement->closeCursor();
        self::assertIsArray($row);

        return is_numeric($row[1] ?? null) ? (int) $row[1] : -1;
    }

    private function relay(string $target, string $stage): PartnerProcess
    {
        $relay = PartnerProcess::start([PHP_BINARY, dirname(__DIR__) . '/Support/SnapshotEndResponseProxy.php', $target, $stage]);
        $this->relays[] = $relay;

        return $relay;
    }

    private function relayed(PartnerProcess $relay): PDO
    {
        $ready = $relay->readLine(12.0);
        if (preg_match('/\AREADY 127\.0\.0\.1:([0-9]+)\z/', $ready, $endpoint) !== 1) {
            self::fail('The test relay did not start.');
        }

        return new PDO('mysql:host=127.0.0.1;port=' . $endpoint[1] . ';dbname=' . self::setting('DATABASE'), self::setting('USER'), self::setting('PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 8,
        ]);
    }

    /**
     * Reads the relay command ledger up to the end marker.
     *
     * @return array{before: list<string>, during: list<string>}
     */
    private function ledgerBetween(PartnerProcess $relay, string $begin, string $end): array
    {
        $ledger = ['before' => [], 'during' => []];
        $part = 'before';
        while (($line = $relay->readLine(12.0)) !== 'COMMAND ' . $end) {
            if ($line === 'COMMAND ' . $begin) {
                $part = 'during';

                continue;
            }
            $ledger[$part][] = $line;
        }

        return $ledger;
    }

    /**
     * Library frames, along the whole previous chain, whose ordinary arguments
     * carry a driver object directly, inside ordinary arrays, or inside a
     * SensitiveParameterValue. Arbitrary object graphs are out of scope.
     *
     * @return list<string>
     */
    private function driverFrames(Throwable $failure): array
    {
        $found = [];
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            foreach ($current->getTrace() as $frame) {
                $data = (array) $frame;
                $class = $data['class'] ?? null;
                if (! is_string($class) || ! str_starts_with($class, 'Maatify\\PhpPersistence\\') || str_starts_with($class, 'Maatify\\PhpPersistence\\Tests\\')) {
                    continue;
                }
                if (self::carriesDriver($data['args'] ?? [])) {
                    $found[] = $class . '::' . $frame['function'];
                }
            }
        }

        return $found;
    }

    private static function carriesDriver(mixed $value, int $depth = 0): bool
    {
        if ($value instanceof SensitiveParameterValue) {
            return self::carriesDriver($value->getValue(), $depth + 1);
        }
        if ($value instanceof PDO || $value instanceof PDOStatement) {
            return true;
        }
        if (is_array($value) && $depth < 16) {
            foreach ($value as $item) {
                if (self::carriesDriver($item, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }
}
