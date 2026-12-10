<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Tests\Integration\Support\PartnerProcess;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException as Failure;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt as Bound;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationTerminalRecord;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Unbound;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim as Claim;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PDOException;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Throwable;

/** Actual production entry points on a real engine: the bound attempt over the existing matched engine. */
final class PdoBoundMatchedMutationIntegrationTest extends IntegrationTestCase
{
    private PDO $observer;
    private string $table;
    /** @var list<PDO> */
    private array $owned = [];
    /** @var list<string> Server sessions of stopped connections that are not yet proven ended. */
    private array $unsettledSessions = [];

    protected function setUp(): void
    {
        $this->observer = $this->connect();
        $this->table = 'it_bound_' . bin2hex(random_bytes(5));
        $this->observer->exec('CREATE TABLE `' . $this->table . '` (id INT PRIMARY KEY,v TINYINT NOT NULL,label VARCHAR(4) NOT NULL,u INT NOT NULL,UNIQUE KEY uq (u)) ENGINE=InnoDB');
        $this->observer->exec("INSERT INTO `$this->table` VALUES (1,7,'abc',10),(2,7,'abc',20)");
    }

    protected function tearDown(): void
    {
        while ($this->owned !== []) {
            $last = array_pop($this->owned);
            unset($last);
        }
        try {
            $unsettled = array_values(array_filter($this->unsettledSessions, fn(string $id): bool => !$this->waitForSessionEnd($id)));
            if ($unsettled === []) {
                $this->observer->exec('DROP TABLE `' . $this->table . '`');
            } else {
                // An unsettled session may still hold locks: send no DDL and leave the table to the disposable database.
                fwrite(STDERR, "Fixture {$this->table} left for the disposable cleanup: a stopped session is not proven ended.\n");
            }
        } catch (Throwable $cleanupFailure) {
            // A secondary cleanup failure is reported, never allowed to hide the test's own failure or to skip the parent cleanup.
            fwrite(STDERR, "Fixture {$this->table} cleanup failed and is left for the disposable cleanup: " . $cleanupFailure::class . "\n");
        } finally {
            parent::tearDown();
        }
    }

    /** @param class-string<PDO> $class */
    private function connection(string $class = PDO::class, bool $emulated = false, bool $buffered = true, int $mode = PDO::ERRMODE_EXCEPTION, bool $strict = true, ?string $relayPort = null): PDO
    {
        $dsn = 'mysql:host=' . ($relayPort === null ? self::setting('HOST') : '127.0.0.1') . ';port=' . ($relayPort ?? self::setting('PORT')) . ';dbname=' . self::setting('DATABASE') . ';charset=utf8mb4';
        $pdo = new $class($dsn, self::setting('USER'), self::setting('PASSWORD'), [PDO::ATTR_ERRMODE => $mode, PDO::ATTR_EMULATE_PREPARES => $emulated, Mysql::ATTR_USE_BUFFERED_QUERY => $buffered, Mysql::ATTR_MULTI_STATEMENTS => false]);
        $pdo->exec($strict ? "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'" : "SET SESSION sql_mode = ''");
        $this->owned[] = $pdo;

        return $pdo;
    }

    private function plan(): Plan
    {
        return new Plan(self::setting('DATABASE'), $this->table, ['id' => Domain::integer(0, 999)], ['v', 'label', 'u']);
    }

    /** @return iterable<string, array{class-string<PDO>, bool, bool, int, bool}> */
    public static function profiles(): iterable
    {
        foreach ([PDO::class, Mysql::class] as $class) {
            foreach ([[false, true, PDO::ERRMODE_EXCEPTION], [true, false, PDO::ERRMODE_SILENT], [false, false, PDO::ERRMODE_WARNING], [true, true, PDO::ERRMODE_EXCEPTION]] as [$emulated, $buffered, $mode]) {
                foreach ([true, false] as $guarded) {
                    yield "$class-$emulated-$buffered-$mode-" . ($guarded ? 'guarded' : 'strict') => [$class, $emulated, $buffered, $mode, $guarded];
                }
            }
        }
    }

    /** @param class-string<PDO> $class */
    #[DataProvider('profiles')]
    public function testChangedNoopAndMissingAreSettledAndTheSameConnectionIsReusable(string $class, bool $emulated, bool $buffered, int $mode, bool $guarded): void
    {
        $pdo = $this->connection($class, $emulated, $buffered, $mode, !$guarded);
        $owner = $guarded ? Owner::guardedNonStrictIdentity($pdo) : Owner::strictIdentity($pdo);

        foreach ([[1, 8, true, Effect::Committed], [1, 8, true, Effect::Committed], [999, 9, false, Effect::NoMatch]] as [$id, $value, $matched, $effect]) {
            $attempt = $owner->newAttempt();
            $before = $attempt->settlement();
            self::assertNull($before);
            self::assertSame($matched, $attempt->runByIdentity($pdo, $this->plan(), $id, ['v' => $value]));
            $receipt = $attempt->settlement();
            self::assertNotNull($receipt);
            self::assertSame(Disposition::IdleConfirmed, $receipt->disposition);
            self::assertSame($matched ? Transaction::Committed : Transaction::RolledBack, $receipt->transactionOutcome);
            self::assertSame($effect, $receipt->operationOutcome);
            self::assertNull($receipt->failureStage);
            self::assertFalse($pdo->inTransaction());
            self::assertFalse($owner->isStopped());
            self::assertSame('8', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=1"), 'The write is durable for another connection.');
            self::assertSame('0', $this->scalar($this->observer, "SELECT COUNT(*) FROM `$this->table` WHERE id=999"));
        }
        self::assertSame($guarded ? '' : 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION', $this->scalar($pdo, 'SELECT @@SESSION.sql_mode'), 'No setting of the Host connection was changed.');
        self::assertSame($mode, $pdo->getAttribute(PDO::ATTR_ERRMODE));
    }

    public function testStrictOwnerRefusesANonStrictSessionAndGuardedOwnerKeepsTheCountGuard(): void
    {
        $loose = $this->connection(strict: false);
        $strictOwner = Owner::strictIdentity($loose);
        $attempt = $strictOwner->newAttempt();
        try {
            $attempt->runByIdentity($loose, $this->plan(), 1, ['v' => 8]);
            self::fail('A strict owner must refuse a non-strict session.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertSame(Disposition::NoAccess, $attempt->settlement()?->disposition);
        }
        self::assertSame('7', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=1"));
        self::assertFalse($strictOwner->isStopped(), 'A known admission refusal sent nothing to settle and clears only its own lease.');
        self::assertFalse($loose->inTransaction());

        $other = $this->connection(strict: false);
        $guarded = Owner::guardedNonStrictIdentity($other);
        $bad = $guarded->newAttempt();
        try {
            $bad->runByIdentity($other, $this->plan(), 1, ['label' => 'abcdef']);
            self::fail('A counted truncation must fail.');
        } catch (Failure $failure) {
            self::assertSame(Stage::Update, $failure->failureStage);
        }
        self::assertSame(Effect::RolledBack, $bad->settlement()?->operationOutcome);
        self::assertSame(Disposition::IdleConfirmed, $bad->settlement()->disposition);
        self::assertSame('abc', $this->scalar($this->observer, "SELECT label FROM `$this->table` WHERE id=1"));
        $good = $guarded->newAttempt();
        self::assertTrue($good->runByIdentity($other, $this->plan(), 1, ['label' => 'xyz']));
        self::assertSame('xyz', $this->scalar($this->observer, "SELECT label FROM `$this->table` WHERE id=1"));
    }

    public function testAcknowledgedFailureRollsBackKeepsTheFirstThrowableAndTheConnectionStaysUsable(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        try {
            $attempt->runByIdentity($pdo, $this->plan(), 1, ['u' => 20]);
            self::fail('The unique key must reject the UPDATE.');
        } catch (Throwable $first) {
            self::assertInstanceOf(PDOException::class, $first, 'The genuine driver Throwable escapes unchanged.');
        }
        $receipt = $attempt->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Stage::Update, $receipt->failureStage);
        self::assertSame(Effect::RolledBack, $receipt->operationOutcome);
        self::assertSame(Transaction::RolledBack, $receipt->transactionOutcome);
        self::assertSame(Disposition::IdleConfirmed, $receipt->disposition);
        self::assertSame('10', $this->scalar($this->observer, "SELECT u FROM `$this->table` WHERE id=1"));
        self::assertFalse($owner->isStopped());
        self::assertTrue($owner->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['u' => 11]), 'Confirmed idle hands the connection back.');
        self::assertSame('11', $this->scalar($this->observer, "SELECT u FROM `$this->table` WHERE id=1"));
    }

    public function testActiveRawTransactionAndExplicitJoinHostAreRefusedWithoutAJoinOrAFallback(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $pdo->beginTransaction();
        $pdo->exec("UPDATE `$this->table` SET v=91 WHERE id=2");

        foreach ([null, Ownership::Owned, Ownership::JoinHost] as $ownership) {
            $attempt = $owner->newAttempt();
            try {
                $attempt->runByIdentity($pdo, $this->plan(), 1, ['v' => 8], $ownership);
                self::fail('A bound attempt never joins a raw Host transaction.');
            } catch (InvalidTransactionConfigurationException) {
                self::assertSame(Disposition::NoAccess, $attempt->settlement()?->disposition);
            }
            self::assertTrue($pdo->inTransaction(), 'The Host transaction is untouched.');
            self::assertSame('91', $this->scalar($pdo, "SELECT v FROM `$this->table` WHERE id=2"));
        }
        self::assertSame('7', $this->scalar($pdo, "SELECT v FROM `$this->table` WHERE id=1"));
        self::assertTrue($pdo->rollBack());
        self::assertTrue($owner->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]), 'No retirement followed the known refusals.');
    }

    public function testForeignPdoIsRefusedBeforeAnyWrite(): void
    {
        $pdo = $this->connection();
        $foreign = $this->connection();
        $attempt = Owner::strictIdentity($pdo)->newAttempt();

        try {
            $attempt->runByIdentity($foreign, $this->plan(), 1, ['v' => 8]);
            self::fail('A foreign connection must be refused.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertSame(Disposition::NoAccess, $attempt->settlement()?->disposition);
        }
        self::assertSame('7', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=1"));
        self::assertTrue(Unbound::withLifecycleFailures()->runByIdentity($foreign, $this->plan(), 1, ['v' => 9]), 'The foreign connection was never claimed.');
    }

    public function testRepeatedCallRefusesWithTheLifecycleTypeAndKeepsTheFirstReceipt(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        self::assertTrue($attempt->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]));
        $receipt = $attempt->settlement();

        try {
            $attempt->runByIdentity($pdo, $this->plan(), 1, ['v' => 9]);
            self::fail('A consumed attempt must refuse.');
        } catch (TransactionLifecycleException) {
            self::assertSame($receipt, $attempt->settlement());
        }
        self::assertSame('8', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=1"));
        self::assertFalse($owner->isStopped());
    }

    /**
     * The running entry and the reentering entry: the same entry, and both mixed directions of the two public entries
     * of one attempt (runByIdentity() and runByIntegerLookup() share its one invocation, DEC-055).
     *
     * @return iterable<string, array{string, string}>
     */
    public static function reentryDirections(): iterable
    {
        yield 'identity, reentered by identity' => ['identity', 'identity'];
        yield 'identity, reentered by integer lookup' => ['identity', 'lookup'];
        yield 'integer lookup, reentered by identity' => ['lookup', 'identity'];
    }

    /** @param array<string, int> $assignments */
    private function runEntry(Bound $attempt, string $entry, PDO $pdo, array $assignments): bool
    {
        return $entry === 'lookup'
            ? $attempt->runByIntegerLookup($pdo, $this->plan(), 1, $assignments)
            : $attempt->runByIdentity($pdo, $this->plan(), 1, $assignments);
    }

    #[DataProvider('reentryDirections')]
    public function testAHandlerThatReentersCannotTakeOrClearTheRunningLease(string $running, string $reentering): void
    {
        $pdo = $this->connection(mode: PDO::ERRMODE_WARNING);
        $owner = Owner::strictIdentity($pdo);
        $first = $owner->newAttempt();
        $second = $owner->newAttempt();
        $seen = [];
        $during = 'unset';
        set_error_handler(function (int $level, string $message) use ($first, $second, $pdo, $reentering, &$seen, &$during): bool {
            if ($seen === []) {
                $during = $first->settlement();
                foreach ([$first, $second] as $attempt) {
                    try {
                        $this->runEntry($attempt, $reentering, $pdo, ['v' => 9]);
                        $seen[] = 'returned';
                    } catch (Throwable $failure) {
                        $seen[] = $failure::class;
                    }
                }
            }

            return true;
        });
        $caught = null;
        try {
            try {
                // A duplicate unique value fails at execute and raises a warning inside the driver call.
                $this->runEntry($first, $running, $pdo, ['u' => 20]);
                self::fail('The UPDATE must be rejected.');
            } catch (Failure $failure) {
                self::assertSame(Stage::Update, $failure->failureStage);
                $caught = $failure;
            }
        } finally {
            restore_error_handler();
        }
        // The running operation keeps its own exact first and terminal record: the reentry replaced neither.
        $record = (new ReflectionProperty(Bound::class, 'terminal'))->getValue($first);
        self::assertInstanceOf(MatchedMutationTerminalRecord::class, $record);
        self::assertSame($caught, $record->first);
        self::assertSame($first->settlement(), $owner->failureOf($first, $caught)?->settlement);

        self::assertSame([TransactionLifecycleException::class, InvalidTransactionConfigurationException::class], $seen);
        self::assertNull($during, 'The running operation has no receipt while a handler reenters.');
        self::assertSame(Disposition::IdleConfirmed, $first->settlement()?->disposition, 'The running operation settled normally.');
        self::assertSame(Effect::RolledBack, $first->settlement()->operationOutcome);
        self::assertSame(Disposition::NoAccess, $second->settlement()?->disposition, 'The busy refusal has its own receipt.');
        self::assertSame('7', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=1"), 'Neither reentrant call wrote.');
        self::assertFalse($owner->isStopped());
        self::assertTrue($this->runEntry($owner->newAttempt(), $reentering, $pdo, ['v' => 8]), 'The lease was handed back: the next attempt runs.');
    }

    public function testLostConnectionRetiresStickyAndNothingClearsIt(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $this->observer->exec('KILL ' . $this->scalar($pdo, 'SELECT CONNECTION_ID()'));
        usleep(200_000);

        $attempt = $owner->newAttempt();
        /** @var list<Throwable> $escaped */
        $escaped = [];
        $returned = null;
        try {
            $returned = $attempt->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
        } catch (Throwable $caught) {
            $escaped[] = $caught;
        }
        // Asserted outside the try block, so a failed assertion can never be mistaken for the expected failure.
        self::assertNull($returned, 'A killed connection never ends in a normal return.');
        self::assertCount(1, $escaped, 'The failure escapes the call.');
        $first = $escaped[0];
        self::assertNotInstanceOf(TransactionLifecycleException::class, $first);
        self::assertSame(Disposition::DiscardRequired, $attempt->settlement()?->disposition, 'An unconfirmed end never reads as clearance.');
        self::assertSame($first, self::terminalOf($attempt)->first, 'The escaping Throwable is the terminal record\'s exact first Throwable.');
        self::assertTrue($owner->isStopped());

        $next = $owner->newAttempt();
        try {
            $next->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
            self::fail('A retired connection must refuse.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertSame(Disposition::NoAccess, $next->settlement()?->disposition);
        }
        try {
            Owner::strictIdentity($pdo);
            self::fail('No new owner clears a retirement.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertTrue($owner->isStopped());
        }
        try {
            Unbound::withLifecycleFailures()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
            self::fail('The legacy path sees the retired connection as claimed.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertTrue($owner->isStopped());
        }
    }

    public function testUnboundCapabilitiesKeepTheirPublishedBehaviorBesideAnIdleOwner(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);

        foreach ([new Unbound(), Unbound::withLifecycleFailures()] as $attempt) {
            self::assertTrue($attempt->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]));
            self::assertSame(Disposition::IdleConfirmed, $attempt->settlement()?->disposition);
        }
        self::assertTrue($owner->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 9]), 'Legacy handback leaves the registered owner usable.');
        self::assertInstanceOf(Bound::class, $owner->newAttempt());
    }

    /** @return iterable<string, array{string, Transaction, Effect, Stage, string}> */
    public static function commitBoundaries(): iterable
    {
        yield 'COMMIT sent, reply lost' => ['after', Transaction::Unknown, Effect::Unknown, Stage::Commit, 'SERVER OK WITHHELD'];
        yield 'COMMIT acknowledged, post-check fails' => ['after-ack', Transaction::Committed, Effect::Committed, Stage::Confirmation, 'SERVER OK FORWARDED'];
    }

    #[DataProvider('commitBoundaries')]
    public function testCommitBoundaryLossesRetireStickyWithoutBlindRollbackOrRetry(
        string $fault,
        Transaction $transaction,
        Effect $effect,
        Stage $stage,
        string $ledger,
    ): void {
        $relay = PartnerProcess::start([PHP_BINARY, dirname(__DIR__) . '/Support/SnapshotEndResponseProxy.php', 'COMMIT AND NO CHAIN NO RELEASE', $fault]);
        $pdo = null;
        try {
            $ready = $relay->readLine(10.0);
            self::assertMatchesRegularExpression('/\AREADY 127\.0\.0\.1:[0-9]+\z/', $ready);
            $pdo = $this->connection(relayPort: substr($ready, strlen('READY 127.0.0.1:')));
            $owner = Owner::strictIdentity($pdo);
            $attempt = $owner->newAttempt();
            try {
                $attempt->runByIdentity($pdo, $this->plan(), 1, ['v' => 35]);
                self::fail('A lost COMMIT boundary cannot return normally.');
            } catch (Throwable $first) {
                self::assertNotInstanceOf(TransactionLifecycleException::class, $first);
            }
            $receipt = $attempt->settlement();
            self::assertNotNull($receipt);
            self::assertSame($effect, $receipt->operationOutcome);
            self::assertSame($transaction, $receipt->transactionOutcome);
            self::assertSame(Disposition::DiscardRequired, $receipt->disposition);
            self::assertSame($stage, $receipt->failureStage);
            self::assertSame($ledger, $relay->readLine(10.0), 'The relay reports whether the COMMIT reply was withheld or forwarded; it is not a complete command ledger.');
            self::assertSame($first, self::terminalOf($attempt)->first, 'The terminal record holds the exact first Throwable.');
            self::assertTrue($owner->isStopped());

            $next = $owner->newAttempt();
            try {
                $next->runByIdentity($pdo, $this->plan(), 1, ['v' => 36]);
                self::fail('A retired connection never gets a blind retry.');
            } catch (InvalidTransactionConfigurationException) {
                self::assertSame(Disposition::NoAccess, $next->settlement()?->disposition);
            }
            self::assertTrue($owner->isStopped(), 'Sticky: nothing cleared the stop.');
            self::assertSame('35', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=1"), 'The accepted COMMIT persisted and no rollback or retry followed.');
        } finally {
            unset($first, $receipt, $attempt, $next, $owner);
            $pdo = null;
            $relay->stop();
        }
    }

    public function testExternalFirstThrowableEscapesByExactIdentityAndIsRecordedOnce(): void
    {
        $pdo = $this->connection(mode: PDO::ERRMODE_WARNING);
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $known = new TransactionLifecycleException('external host failure');
        set_error_handler(static function () use ($known): never {
            throw $known;
        });
        try {
            $attempt->runByIdentity($pdo, $this->plan(), 1, ['u' => 20]);
            self::fail('The handler throws during the driver call.');
        } catch (Throwable $caught) {
            self::assertSame($known, $caught, 'An external Throwable, even of the lifecycle type, is never reclassified.');
        } finally {
            restore_error_handler();
        }
        self::assertSame($known, self::terminalOf($attempt)->first);
        self::assertNotNull($attempt->settlement());
        self::assertSame($attempt->settlement(), self::terminalOf($attempt)->settlement);
    }

    public function testLostAuthorityMidOperationFailsClosedWithoutTouchingAnythingElse(): void
    {
        $pdo = $this->connection(mode: PDO::ERRMODE_WARNING);
        $sessionId = $this->scalar($pdo, 'SELECT CONNECTION_ID()'); // Read before any attempt exists, under the Host's own authority.
        $this->unsettledSessions[] = $sessionId; // Until proven ended, no DDL may be sent for this fixture.
        $ended = false;
        try {
            $owner = Owner::strictIdentity($pdo);
            $attempt = $owner->newAttempt();
            $claims = (new ReflectionProperty(Claim::class, 'claims'))->getValue();
            self::assertInstanceOf(\WeakMap::class, $claims);
            set_error_handler(static function () use ($claims, $pdo): bool {
                unset($claims[$pdo]); // The authority vanishes while the operation is inside a driver call.

                return true;
            });
            try {
                $attempt->runByIdentity($pdo, $this->plan(), 1, ['u' => 20]);
                self::fail('A lost authority is never a normal success.');
            } catch (Failure) {
            } finally {
                restore_error_handler();
            }
            $receipt = $attempt->settlement();
            self::assertNotNull($receipt);
            self::assertSame(Disposition::DiscardRequired, $receipt->disposition, 'Missing handoff never reads as clearance.');
            self::assertTrue($owner->isStopped(), 'An owner that lost authority during its operation is stopped.');
            self::assertTrue($pdo->inTransaction(), 'No blind rollback was sent without authority.');
            $next = $owner->newAttempt();
            try {
                $next->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
                self::fail('No authority remains for another attempt.');
            } catch (InvalidTransactionConfigurationException) {
                self::assertSame(Disposition::NoAccess, $next->settlement()?->disposition);
            }
            self::assertSame('7', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=1"));
        } finally {
            // No SQL on the stopped connection, whatever happened above: the Host disposes of it and the observer
            // waits a bounded time for the server to end the session. Nothing here can replace the first failure.
            $this->forget($pdo);
            unset($pdo, $owner, $attempt, $next, $receipt, $claims);
            $ended = $this->waitForSessionEnd($sessionId);
            if ($ended) {
                $this->unsettledSessions = array_values(array_diff($this->unsettledSessions, [$sessionId]));
            }
        }
        self::assertTrue($ended, 'The disposed session must end on the server.');
    }

    /** Drops the fixture's own reference to a connection that the Host disposes of. */
    private function forget(PDO $connection): void
    {
        $this->owned = array_values(array_filter($this->owned, static fn(PDO $kept): bool => $kept !== $connection));
    }

    /**
     * Whether the observer positively read that the server ended the session. A failed observer read is no proof:
     * it answers false at once, without an exception, so a primary failure in flight is never replaced. The wait
     * is bounded by a number of polls; no absolute duration is claimed.
     */
    private function waitForSessionEnd(string $sessionId, ?PDO $observer = null): bool
    {
        $observer ??= $this->observer;
        for ($attempt = 0; $attempt < 30; ++$attempt) {
            gc_collect_cycles();
            try {
                $statement = $observer->query('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ' . (int) $sessionId);
                $count = $statement === false ? null : $statement->fetchColumn();
            } catch (Throwable) {
                return false;
            }
            if ($count === false || $count === null) {
                return false;
            }
            if ((string) $count === '0') {
                return true;
            }
            usleep(100_000);
        }

        return false;
    }

    public function testFailedObserverReadIsNeverProofOfSessionEndAndNeverReplacesThePrimaryFailure(): void
    {
        $unusable = $this->connection();
        $this->observer->exec('KILL ' . $this->scalar($unusable, 'SELECT CONNECTION_ID()'));
        usleep(200_000);
        $primary = new \RuntimeException('primary failure in flight');
        /** @var \ArrayObject<int, bool> $proofs */
        $proofs = new \ArrayObject();
        try {
            try {
                throw $primary;
            } finally {
                $proofs[] = $this->waitForSessionEnd('1', $unusable);
            }
        } catch (Throwable $caught) {
            self::assertSame($primary, $caught, 'A secondary observer failure never replaces the primary failure.');
        }
        self::assertSame([false], $proofs->getArrayCopy(), 'A failed observer read is not proof that a session ended.');
    }

    private static function terminalOf(Bound $attempt): MatchedMutationTerminalRecord
    {
        $record = (new ReflectionProperty(Bound::class, 'terminal'))->getValue($attempt);
        self::assertInstanceOf(MatchedMutationTerminalRecord::class, $record);

        return $record;
    }
}
