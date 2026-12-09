<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use LogicException;
use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as MatchedOutcome;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum as HostAction;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum as Outcome;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt as Bound;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

/**
 * Actual production entry points on a real engine for the owner's resource scopes, trusted Host work and the bounded
 * composite stop (#132 S1-U4). A consumer-shaped composite takes a real named lock (GET_LOCK) and releases it
 * (RELEASE_LOCK) inside trusted callbacks only: this domain SQL is test code, never a library feature. Persisted state
 * and the lock are read from a second connection. Nothing here is a simulated driver; the scripted boundary faults
 * are in the unit suite.
 */
final class PdoMatchedMutationCompositeScopeIntegrationTest extends IntegrationTestCase
{
    private PDO $observer;
    private string $table;
    private string $lock;
    /** @var list<PDO> */
    private array $owned = [];
    /** @var list<string> Server sessions of the fixture's connections that are not yet proven ended. */
    private array $sessions = [];
    private bool $registered = true;
    private bool $created = false;

    protected function setUp(): void
    {
        $this->observer = $this->connect();
        $this->table = 'it_scope_' . bin2hex(random_bytes(5));
        $this->lock = 'it_lock_' . $this->table;
        $this->created = $this->observer->exec('CREATE TABLE `' . $this->table . '` (id INT PRIMARY KEY,v TINYINT NOT NULL,u INT NOT NULL,UNIQUE KEY uq (u)) ENGINE=InnoDB') !== false;
        $this->observer->exec("INSERT INTO `$this->table` VALUES (1,7,10),(2,7,20),(3,7,30)");
    }

    protected function tearDown(): void
    {
        try {
            while ($this->owned !== []) {
                array_pop($this->owned);
            }
            gc_collect_cycles();
            $outcome = $this->created ? RootFixtureCleanup::dropWhenEnded($this->observer, $this->table, $this->sessions, $this->registered) : RootFixtureCleanup::LEFT_UNPROVEN;
            if ($outcome !== RootFixtureCleanup::DROPPED) {
                fwrite(STDERR, "Fixture {$this->table} {$outcome}; it is left for the disposable cleanup.\n");
            }
        } finally {
            parent::tearDown();
        }
    }

    /** @param class-string<PDO> $class */
    private function connection(string $class = PDO::class, bool $emulated = false, int $mode = PDO::ERRMODE_EXCEPTION, bool $strict = true, bool $buffered = true): PDO
    {
        $dsn = 'mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE') . ';charset=utf8mb4';
        $pdo = new $class($dsn, self::setting('USER'), self::setting('PASSWORD'), [PDO::ATTR_ERRMODE => $mode, PDO::ATTR_EMULATE_PREPARES => $emulated, Mysql::ATTR_MULTI_STATEMENTS => false, Mysql::ATTR_USE_BUFFERED_QUERY => $buffered]);
        $this->owned[] = $pdo;
        try {
            $this->sessions[] = RootFixtureCleanup::register($pdo);
        } catch (Throwable $failure) {
            $this->registered = false;

            throw $failure;
        }
        $pdo->exec($strict ? "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'" : "SET SESSION sql_mode = ''");

        return $pdo;
    }

    private function plan(): Plan
    {
        return new Plan(self::setting('DATABASE'), $this->table, ['id' => Domain::integer(0, 999)], ['v', 'u']);
    }

    private function stored(string $column, int $id): string
    {
        return $this->scalar($this->observer, "SELECT $column FROM `$this->table` WHERE id=$id");
    }

    private function lockFree(): bool
    {
        return $this->scalar($this->observer, "SELECT IS_FREE_LOCK('$this->lock')") === '1';
    }

    /**
     * The trusted, consumer-shaped acquisition: an affirmative GET_LOCK result and a confirmed cursor close, or a throw.
     * In SILENT and WARNING modes a false return is turned into the caller's own genuine failure.
     */
    private function acquire(Owner $owner): void
    {
        $owner->hostWork(function (PDO $raw): void {
            $statement = $raw->query("SELECT GET_LOCK('$this->lock', 0)");
            if ($statement === false) {
                throw new RuntimeException('The lock acquisition was not acknowledged.');
            }
            $acquired = $statement->fetchColumn();
            if ($statement->closeCursor() !== true || (string) $acquired !== '1') {
                throw new RuntimeException('The lock was not affirmatively acquired.');
            }
        });
    }

    /** The trusted release statement itself: an affirmative RELEASE_LOCK result and a confirmed cursor close, or a throw. */
    private function releaseOn(PDO $raw): void
    {
        $statement = $raw->query("SELECT RELEASE_LOCK('$this->lock')");
        if ($statement === false) {
            throw new RuntimeException('The lock release was not acknowledged.');
        }
        $released = $statement->fetchColumn();
        if ($statement->closeCursor() !== true || (string) $released !== '1') {
            throw new RuntimeException('The lock was not affirmatively released.');
        }
    }

    /** @return iterable<string, array{class-string<PDO>, bool, int, bool, bool}> */
    public static function profiles(): iterable
    {
        foreach ([PDO::class, Mysql::class] as $class) {
            foreach ([[false, PDO::ERRMODE_EXCEPTION, true], [true, PDO::ERRMODE_SILENT, true], [false, PDO::ERRMODE_WARNING, false], [true, PDO::ERRMODE_EXCEPTION, false]] as [$emulated, $mode, $buffered]) {
                foreach ([true, false] as $guarded) {
                    yield "$class-$emulated-$mode-" . ($buffered ? 'buffered' : 'unbuffered') . '-' . ($guarded ? 'guarded' : 'strict') => [$class, $emulated, $mode, $buffered, $guarded];
                }
            }
        }
    }

    /** @param class-string<PDO> $class */
    #[DataProvider('profiles')]
    public function testABasicScopeHoldsItsResourceAcrossHostWorkAndSequentialOwnedOperationsWithoutTransactionControl(string $class, bool $emulated, int $mode, bool $buffered, bool $guarded): void
    {
        $pdo = $this->connection($class, $emulated, $mode, ! $guarded, $buffered);
        $owner = $guarded ? Owner::guardedNonStrictIdentity($pdo) : Owner::strictIdentity($pdo);
        $attempts = [];
        $seen = [];
        $payload = $owner->scope(function (Owner $context) use ($owner, $pdo, &$attempts, &$seen): string {
            self::assertSame($owner, $context, 'The same owner is passed exactly once.');
            $seen[] = $pdo->inTransaction();
            $this->acquire($context);
            self::assertFalse($this->lockFree(), 'The named lock is really held by the scope\'s session.');
            foreach ([[1, 8, true], [999, 5, false], [2, 9, true]] as [$id, $value, $expected]) {
                $attempt = $context->newAttempt();
                self::assertSame($expected, $attempt->runByIdentity($pdo, $this->plan(), $id, ['v' => $value]));
                $attempts[] = $attempt;
                $seen[] = $pdo->inTransaction();
            }
            self::assertSame(['8', '9'], [$this->stored('v', 1), $this->stored('v', 2)], 'A Basic true is committed by its own confirmed end, inside the scope.');
            $context->hostWork(fn(PDO $raw) => $this->releaseOn($raw));

            return 'payload';
        });

        self::assertSame('payload', $payload);
        self::assertSame([false, false, false, false], $seen, 'The scope itself never starts, commits or rolls back a transaction.');
        foreach ($attempts as $index => $attempt) {
            self::assertSame(Disposition::IdleConfirmed, $attempt->settlement()?->disposition, 'Every Owned operation confirmed its own idle end.');
            self::assertSame($index === 1 ? MatchedOutcome::RolledBack : MatchedOutcome::Committed, $attempt->settlement()->transactionOutcome);
        }
        self::assertTrue($this->lockFree(), 'The normal path released the lock exactly once.');
        self::assertFalse($owner->isStopped(), 'A proven scope handback leaves the owner usable.');
        self::assertSame('done', $owner->scope(static fn(): string => 'done'), 'The next independent scope is admitted.');
        self::assertTrue($owner->newAttempt()->runByIdentity($pdo, $this->plan(), 3, ['v' => 6]), 'A standalone Basic attempt still runs after the scopes.');
        self::assertSame('6', $this->stored('v', 3));
    }

    /** @return iterable<string, array{bool, int, bool}> */
    public static function rootProfiles(): iterable
    {
        yield 'native-exception-buffered' => [false, PDO::ERRMODE_EXCEPTION, true];
        yield 'emulated-silent-buffered' => [true, PDO::ERRMODE_SILENT, true];
        yield 'native-warning-unbuffered' => [false, PDO::ERRMODE_WARNING, false];
    }

    #[DataProvider('rootProfiles')]
    public function testAProfessionalRootAndItsResourceScopeJoinTheRootAndCommitOnlyAtTheRoot(bool $emulated, int $mode, bool $buffered): void
    {
        $pdo = $this->connection(PDO::class, $emulated, $mode, true, $buffered);
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $direct = null;
        $scoped = null;
        $result = $root->run(function (Owner $context) use ($pdo, &$direct, &$scoped): ?bool {
            $direct = $context->newAttempt();
            self::assertTrue($direct->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]));
            $context->hostWork(static fn(PDO $raw): bool => $raw->inTransaction());
            $inner = $context->scope(function (Owner $scope) use ($pdo, &$scoped): bool {
                $this->acquire($scope);
                $scoped = $scope->newAttempt();
                $matched = $scoped->runByIdentity($pdo, $this->plan(), 2, ['v' => 9]);
                $scope->hostWork(fn(PDO $raw) => $this->releaseOn($raw));

                return $matched;
            });
            self::assertTrue($inner);
            self::assertSame(['7', '7'], [$this->stored('v', 1), $this->stored('v', 2)], 'Children stay pending until the root commits.');

            return $direct->settlement() === null ? null : false;
        });

        self::assertFalse($result, 'A false payload is an ordinary result, not a rollback command.');
        foreach ([$direct, $scoped] as $child) {
            self::assertInstanceOf(Bound::class, $child);
            self::assertSame(Effect::PendingHost, $child->settlement()?->operationOutcome, 'A child true is PendingHost, never committed.');
            self::assertSame(Disposition::HostActiveConfirmed, $child->settlement()->disposition);
        }
        self::assertSame(Outcome::Committed, $root->settlement()?->transactionOutcome);
        self::assertSame(['8', '9'], [$this->stored('v', 1), $this->stored('v', 2)]);
        self::assertTrue($this->lockFree());
        self::assertFalse($owner->isStopped());
        self::assertSame('next', $owner->newTransaction()->run(static fn(): string => 'next'), 'The owner issues the next root.');
    }

    /** @return iterable<string, array{int}> */
    public static function modes(): iterable
    {
        yield 'exception' => [PDO::ERRMODE_EXCEPTION];
        yield 'silent' => [PDO::ERRMODE_SILENT];
        yield 'warning' => [PDO::ERRMODE_WARNING];
    }

    #[DataProvider('modes')]
    public function testAQualifiedBasicChildFailureGetsExactlyOneCleanupThenAStickyStop(int $mode): void
    {
        $pdo = $this->connection(PDO::class, false, $mode);
        $owner = Owner::strictIdentity($pdo);
        $issuedBefore = $owner->newAttempt();
        $calls = 0;
        $first = null;
        $failed = null;
        $warnings = 0;
        $escapedFirst = null;
        // WARNING mode really emits the driver's PHP warning; it is counted, never turned into a Throwable.
        set_error_handler(static function () use (&$warnings): bool {
            ++$warnings;

            return true;
        });
        try {
            $owner->scope(function (Owner $context) use ($pdo, &$calls, &$first, &$failed): void {
                $this->acquire($context);
                $failed = $context->newAttempt();
                try {
                    $failed->runByIdentity($pdo, $this->plan(), 2, ['u' => 30]);
                    self::fail('The unique key rejects the UPDATE.');
                } catch (Throwable $primary) {
                    $first = $primary;
                    $context->stopAfterCompositeFailure($primary, function () use ($pdo, &$calls): void {
                        ++$calls;
                        $this->releaseOn($pdo);
                    });

                    throw $primary;
                }
            });
        } catch (Throwable $escaped) {
            self::assertSame($first, $escaped, 'The exact primary escapes the scope unchanged.');
            $escapedFirst = $escaped;
        } finally {
            restore_error_handler();
        }
        self::assertSame($mode === PDO::ERRMODE_WARNING ? 1 : 0, $warnings, 'Only WARNING mode emits the native warning, once.');
        self::assertSame(Disposition::IdleConfirmed, $failed?->settlement()?->disposition, 'The failed operation confirmed its own rollback and idle end.');
        self::assertInstanceOf(Throwable::class, $escapedFirst);
        $evidence = $owner->failureOf($failed, $escapedFirst);
        self::assertNotNull($evidence);
        self::assertSame($failed->settlement(), $evidence->settlement, 'The same historical receipt.');
        self::assertTrue($evidence->verifiedTargetExecuteDuplicate, 'E1: the verified intended duplicate, in every error mode.');
        self::assertSame(1, $calls, 'A qualified cleanup is called exactly once.');
        self::assertTrue($this->lockFree(), 'The trusted cleanup really released the lock.');
        self::assertSame('20', $this->stored('u', 2), 'The rejected UPDATE left no trace.');
        self::assertTrue($owner->isStopped(), 'The composite stop is sticky even after a successful cleanup.');
        $this->assertStoppedOwnerRefusesEverything($owner, $pdo, $issuedBefore);
    }

    public function testAQualifiedProfessionalChildFailureGetsOneCleanupAndTheRootSendsNothingMore(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $calls = 0;
        $first = null;
        $failed = null;
        $ledger = new CompositeLedger();
        $escapedFirst = null;
        try {
            $root->run(function (Owner $context) use ($pdo, &$calls, &$first, &$failed, $ledger): void {
                $this->acquire($context);
                $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
                $failed = $context->newAttempt();
                try {
                    $failed->runByIdentity($pdo, $this->plan(), 2, ['u' => 30]);
                } catch (Throwable $primary) {
                    $first = $primary;
                    $ledger->childReceipt = $failed->settlement(); // As the child returned, before the root decides.
                    $context->stopAfterCompositeFailure($primary, function () use ($pdo, &$calls, $ledger): void {
                        ++$calls;
                        $this->releaseOn($pdo);
                        $ledger->questions = $this->questions($pdo); // The last statement before the root decides.
                    });

                    throw $primary;
                }
            });
            self::fail('The primary escapes.');
        } catch (Throwable $escaped) {
            self::assertSame($first, $escaped, 'The root fails with the exact primary.');
            $escapedFirst = $escaped;
        }
        self::assertSame(Disposition::HostActiveConfirmed, $failed?->settlement()?->disposition, 'The failed child confirmed its local undo with the root still active.');
        self::assertSame($ledger->childReceipt, $failed->settlement(), 'The child receipt is never rewritten by the root\'s end.');
        self::assertInstanceOf(Throwable::class, $escapedFirst);
        $evidence = $owner->failureOf($failed, $escapedFirst);
        self::assertNotNull($evidence);
        self::assertSame($failed->settlement(), $evidence->settlement);
        self::assertTrue($evidence->verifiedTargetExecuteDuplicate, 'E1 of the child stays as it returned.');
        self::assertSame(1, $calls);
        self::assertTrue($this->lockFree());
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Outcome::Unknown, $receipt->transactionOutcome, 'No COMMIT or ROLLBACK was sent after the stop.');
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
        self::assertIsInt($ledger->questions);
        self::assertSame($ledger->questions + 1, $this->questions($pdo), 'Statement ledger: after the cleanup the root dispatched no probe, witness release, COMMIT or ROLLBACK; only this read itself.');
        self::assertSame('7', $this->stored('v', 1), 'The earlier pending write is not visible; it is unsettled, not described as rolled back.');
        self::assertTrue($owner->isStopped());
    }

    /**
     * Every report that is not the exact, current, usable first failure of this scope gets no cleanup call, and the
     * resource is still stopped.
     *
     * @return iterable<string, array{string}>
     */
    public static function unqualified(): iterable
    {
        foreach (['missing-closure', 'look-alike', 'translated', 'stale-after-host-work', 'stale-after-later-operation', 'no-access', 'no-operation'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('unqualified')]
    public function testAnUnqualifiedReportGetsZeroCleanupAndStillStops(string $case): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $calls = 0;
        $cleanup = function () use ($pdo, &$calls): void {
            ++$calls;
            $this->releaseOn($pdo);
        };
        $payload = null;
        try {
            $payload = $owner->scope(function (Owner $context) use ($pdo, $case, $cleanup): string {
                $this->acquire($context);
                $primary = null;
                if ($case === 'no-access') {
                    try {
                        $context->newAttempt()->runByIdentity($pdo, $this->plan(), 2, ['v' => 1], Ownership::JoinHost);
                    } catch (InvalidTransactionConfigurationException $refused) {
                        $primary = $refused;
                    }
                } elseif ($case !== 'no-operation') {
                    try {
                        $context->newAttempt()->runByIdentity($pdo, $this->plan(), 2, ['u' => 30]);
                    } catch (Throwable $failure) {
                        $primary = $failure;
                    }
                } else {
                    $primary = new LogicException('domain failure without an operation');
                }
                self::assertNotNull($primary);
                if ($case === 'stale-after-host-work') {
                    $context->hostWork(static fn(PDO $raw): bool => $raw->inTransaction());
                }
                if ($case === 'stale-after-later-operation') {
                    $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
                }
                $reported = match ($case) {
                    'look-alike' => new LogicException($primary->getMessage()),
                    'translated' => new LogicException('translated', 0, $primary),
                    default => $primary,
                };
                $context->stopAfterCompositeFailure($reported, $case === 'missing-closure' ? null : $cleanup);

                return 'swallowed';
            });
        } catch (Throwable) {
        }
        self::assertNull($payload, 'A swallowed composite stop never returns the payload.');
        self::assertSame(0, $calls, 'No cleanup is called without a current qualified eligibility.');
        self::assertFalse($this->lockFree(), 'The lock stays held: no release is attempted on an unqualified report.');
        self::assertTrue($owner->isStopped());
    }

    public function testAHostWorkFailureBeforeAnyOperationStopsAtOnceWithZeroReleaseAndTheLockStaysServerSide(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $failure = null;
        $escapes = 0;
        try {
            $owner->scope(function (Owner $context) use (&$failure): void {
                $this->acquire($context);
                try {
                    $context->hostWork(static fn(PDO $raw) => $raw->query('SELECT * FROM `it_missing_table_for_scope`'));
                } catch (Throwable $read) {
                    $failure = $read;
                    // A later report cannot revive the resource: there is no operation receipt to qualify a cleanup.
                    $context->stopAfterCompositeFailure($read, static function (): void {
                        throw new LogicException('Never called.');
                    });

                    throw $read;
                }
            });
        } catch (Throwable $escaped) {
            ++$escapes;
            self::assertInstanceOf(\PDOException::class, $escaped, 'The genuine driver failure of the trusted callback.');
            self::assertSame($failure, $escaped, 'The exact external Throwable escapes unchanged.');
        }
        self::assertSame(1, $escapes);
        self::assertFalse($this->lockFree(), 'No release was attempted: the lock stays with the stopped session.');
        self::assertTrue($owner->isStopped());
    }

    public function testCleanupOnlyRefusesEveryParticipatingAccessAndAFailedCleanupIsSecondaryOnly(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $refusals = [];
        $first = null;
        $escaped = null;
        try {
            $owner->scope(function (Owner $context) use ($pdo, &$refusals, &$first): void {
                $this->acquire($context);
                try {
                    $context->newAttempt()->runByIdentity($pdo, $this->plan(), 2, ['u' => 30]);
                } catch (Throwable $primary) {
                    $first = $primary;
                    $context->stopAfterCompositeFailure($primary, function () use ($context, $pdo, $primary, &$refusals): void {
                        foreach ([
                            'hostWork' => static fn() => $context->hostWork(static fn(): int => 1),
                            'operation' => fn() => $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]),
                            'scope' => static fn() => $context->scope(static fn(): int => 1),
                            'root' => static fn() => $context->newTransaction()->run(static fn(): int => 1),
                            'stop' => static fn() => $context->stopAfterCompositeFailure($primary, static fn(): int => 1),
                        ] as $name => $access) {
                            try {
                                $access();
                                $refusals[$name] = 'allowed';
                            } catch (Throwable $refused) {
                                $refusals[$name] = $refused::class;
                            }
                        }

                        throw new RuntimeException('The trusted release failed.');
                    });

                    throw $primary;
                }
            });
        } catch (Throwable $out) {
            $escaped = $out;
        }
        self::assertSame($first, $escaped, 'A failed cleanup never replaces the primary.');
        self::assertSame([
            'hostWork' => TransactionLifecycleException::class,
            'operation' => InvalidTransactionConfigurationException::class,
            'scope' => TransactionLifecycleException::class,
            'root' => InvalidTransactionConfigurationException::class,
            'stop' => TransactionLifecycleException::class,
        ], $refusals, 'CleanupOnly refuses every participating access.');
        self::assertFalse($this->lockFree(), 'The failed cleanup did not release, and nothing tried again.');
        self::assertTrue($owner->isStopped());
        self::assertSame('7', $this->stored('v', 1), 'The refused operation wrote nothing.');
    }

    public function testACommittedBasicWriteStaysDurableWhenTheNormalReleaseFails(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $release = new RuntimeException('release failed');
        $escaped = null;
        try {
            $owner->scope(function (Owner $context) use ($pdo, $release): void {
                $this->acquire($context);
                $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
                $context->hostWork(static function () use ($release): never {
                    throw $release;
                });
            });
        } catch (Throwable $out) {
            $escaped = $out;
        }
        self::assertSame($release, $escaped, 'The release failure is the primary when no other exists.');
        self::assertSame('8', $this->stored('v', 1), 'The Basic write was already committed by its own end.');
        self::assertFalse($this->lockFree(), 'No second release is attempted.');
        self::assertTrue($owner->isStopped());
    }

    public function testASwallowedStopInsideARootScopeNeverCommitsAndEscapesAsTheExactPrimary(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $first = null;
        $escaped = null;
        try {
            $root->run(function (Owner $context) use ($pdo, &$first): string {
                try {
                    $context->scope(function (Owner $scope) use ($pdo, &$first): void {
                        $scope->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
                        $first = new LogicException('domain failure');
                        $scope->stopAfterCompositeFailure($first);
                    });
                } catch (Throwable) {
                }

                return 'payload';
            });
        } catch (Throwable $out) {
            $escaped = $out;
        }
        self::assertInstanceOf(LogicException::class, $first);
        self::assertSame($first, $escaped, 'The root fails with the exact recorded primary, never with a payload.');
        self::assertSame(Outcome::Unknown, $root->settlement()?->transactionOutcome, 'Nothing was ended after the stop.');
        self::assertSame('7', $this->stored('v', 1));
        self::assertTrue($owner->isStopped());
    }

    public function testRefusalsDecidedInMemoryAndARawActiveTransactionRefusedAfterAdmissionReads(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $outside = [];
        foreach ([
            'hostWork' => static fn() => $owner->hostWork(static fn(): int => 1),
            'stop' => static fn() => $owner->stopAfterCompositeFailure(new LogicException('x'), static fn(): int => 1),
        ] as $name => $call) {
            try {
                $call();
            } catch (Throwable $refused) {
                $outside[$name] = $refused::class;
            }
        }
        self::assertSame(['hostWork' => TransactionLifecycleException::class, 'stop' => TransactionLifecycleException::class], $outside);
        self::assertFalse($owner->isStopped(), 'A misuse outside a scope changes nothing.');

        $inside = [];
        $owner->scope(function (Owner $context) use ($pdo, &$inside): void {
            foreach ([
                'nested-scope' => static fn() => $context->scope(static fn(): int => 1),
                'root-in-basic' => static fn() => $context->newTransaction()->run(static fn(): int => 1),
                'join-in-basic' => fn() => $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8], Ownership::JoinHost),
            ] as $name => $call) {
                try {
                    $call();
                } catch (Throwable $refused) {
                    $inside[$name] = $refused::class;
                }
            }
        });
        self::assertSame([
            'nested-scope' => TransactionLifecycleException::class,
            'root-in-basic' => InvalidTransactionConfigurationException::class,
            'join-in-basic' => InvalidTransactionConfigurationException::class,
        ], $inside);
        self::assertFalse($owner->isStopped(), 'Known refusals inside a scope leave a usable resource.');

        $owner->newTransaction()->run(function (Owner $context) use ($pdo): void {
            $context->scope(function (Owner $scope) use ($pdo): void {
                try {
                    $scope->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8], Ownership::Owned);
                    self::fail('An explicit Owned is refused inside a root scope.');
                } catch (InvalidTransactionConfigurationException) {
                }
            });
        });

        $pdo->beginTransaction();
        $ran = false;
        try {
            $owner->scope(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('A raw active transaction is refused.');
        } catch (InvalidTransactionConfigurationException) {
        }
        self::assertFalse($ran, 'No workload ran.');
        self::assertTrue($pdo->inTransaction(), 'The Host transaction was not touched.');
        $pdo->rollBack();
        self::assertFalse($owner->isStopped(), 'A known refusal hands back only its own lease.');
        self::assertSame('again', $owner->scope(static fn(): string => 'again'));
    }

    public function testAnAbandonedFiberInsideHostWorkStopsTheResourceWithoutAnyRelease(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $issuedBefore = $owner->newAttempt();
        $fiber = new \Fiber(function () use ($owner): void {
            $owner->scope(function (Owner $context): void {
                $this->acquire($context);
                $context->hostWork(static function (): void {
                    \Fiber::suspend();
                });
            });
        });
        $fiber->start();
        self::assertTrue($fiber->isSuspended());
        self::assertFalse($this->lockFree());
        $fiber = null;
        gc_collect_cycles();
        self::assertTrue($owner->isStopped(), 'The interrupted lifecycle stopped the resource in memory.');
        self::assertFalse($this->lockFree(), 'No release was sent on the interrupted path.');
        $this->assertStoppedOwnerRefusesEverything($owner, $pdo, $issuedBefore);
    }

    /**
     * The session's own server statement counter, read by the test itself on the Host connection (test evidence only,
     * never library SQL). Two consecutive reads differ by exactly one: the read itself.
     */
    private function questions(PDO $pdo): int
    {
        $statement = $pdo->query("SHOW SESSION STATUS LIKE 'Questions'");
        self::assertInstanceOf(\PDOStatement::class, $statement);
        $row = $statement->fetch(PDO::FETCH_NUM);
        self::assertTrue($statement->closeCursor());
        self::assertIsArray($row);
        self::assertIsNumeric($row[1] ?? null);

        return (int) $row[1];
    }

    public function testTheStatementLedgerControlCountsOnlyItsOwnRead(): void
    {
        $pdo = $this->connection();
        $first = $this->questions($pdo);
        self::assertSame($first + 1, $this->questions($pdo), 'Control: nothing between two reads moves the ledger by more than the read itself.');
        $this->scalar($pdo, 'SELECT 1');
        self::assertSame($first + 3, $this->questions($pdo), 'Control: one statement in between is counted.');
    }

    public function testARawAliasSessionChangeBetweenOperationsRetiresTheNextOperationBeforeAnyControl(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $failed = null;
        $first = null;
        $ledger = new CompositeLedger();
        $escaped = null;
        try {
            $owner->scope(function (Owner $context) use ($pdo, &$failed, &$first, $ledger): string {
                self::assertTrue($context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]));
                // Host misuse outside hostWork: a raw alias changes the session the scope verified.
                $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
                $failed = $context->newAttempt();
                try {
                    $failed->runByIdentity($pdo, $this->plan(), 2, ['v' => 9]);
                } catch (Throwable $caught) {
                    $first = $caught; // Swallowed on purpose.
                }
                $ledger->questions = $this->questions($pdo);

                return 'payload';
            });
        } catch (Throwable $out) {
            $escaped = $out;
        }
        self::assertInstanceOf(\Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException::class, $first, 'The operation refused another session than the frame verified.');
        self::assertSame($first, $escaped, 'The swallowed operation\'s exact first escapes the scope; nothing is manufactured.');
        self::assertSame(Disposition::DiscardRequired, $failed?->settlement()?->disposition, 'Not a known refusal: the operation retired the connection.');
        self::assertSame(Effect::NotRun, $failed->settlement()->operationOutcome);
        self::assertNotNull($owner->failureOf($failed, $first), 'Its exact evidence stays readable.');
        self::assertIsInt($ledger->questions);
        self::assertSame($ledger->questions + 1, $this->questions($pdo), 'Statement ledger: no handback proof or other library statement after the scope returned.');
        self::assertSame('8', $this->stored('v', 1), 'The earlier Basic write was committed by its own end.');
        self::assertSame('7', $this->stored('v', 2), 'The refused operation sent no START and no write.');
        self::assertTrue($owner->isStopped());
    }

    /**
     * Consumer-shaped Basic path with no mutation: an affirmative acquisition (cursor closed), an operation that matches
     * nothing (an Owned rollback and confirmed idle end), and the normal affirmative release; the payload returns after
     * the handback proof and nothing stops.
     */
    public function testABasicScopeWithANoMatchOperationAndANormalReleaseReturnsItsPayload(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $attempt = null;
        $payload = $owner->scope(function (Owner $scope) use ($pdo, &$attempt): string {
            $this->acquire($scope);
            self::assertFalse($this->lockFree());
            $attempt = $scope->newAttempt();
            self::assertFalse($attempt->runByIdentity($pdo, $this->plan(), 999, ['v' => 9]), 'No row matched.');
            $scope->hostWork(fn(PDO $raw) => $this->releaseOn($raw));

            return 'payload';
        });

        self::assertSame('payload', $payload);
        self::assertSame(Effect::NoMatch, $attempt?->settlement()?->operationOutcome);
        self::assertSame(Disposition::IdleConfirmed, $attempt->settlement()->disposition);
        self::assertSame(MatchedOutcome::RolledBack, $attempt->settlement()->transactionOutcome);
        self::assertTrue($this->lockFree());
        self::assertSame(['7', '7'], [$this->stored('v', 1), $this->stored('v', 2)], 'No mutation.');
        self::assertFalse($owner->isStopped());
    }

    /**
     * Lead R3 F143-06, native: the consumer's trusted read-only decision under the held resource, before any matched
     * operation. An affirmative acquisition (cursor closed), a distinct trusted read whose missing result is a normal
     * no-write decision with its cursor released, the normal affirmative release and the scope's handback; no matched
     * attempt is ever created. The failed fetch or close contrast of that same read is simulated in the lifecycle test.
     */
    public function testATrustedPreOperationReadWithAMissingResultReleasesAndHandsBackWithoutAnyMatchedAttempt(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $payload = $owner->scope(function (Owner $scope): string {
            $this->acquire($scope);
            $found = $scope->hostWork(function (PDO $raw): ?string {
                $statement = $raw->query("SELECT v FROM `$this->table` WHERE id = 999");
                if (! $statement instanceof \PDOStatement) {
                    throw new RuntimeException('The trusted read was not acknowledged.');
                }
                $row = $statement->fetch(PDO::FETCH_NUM);
                if ($statement->closeCursor() !== true) {
                    throw new RuntimeException('The trusted read cursor was not released.');
                }

                return is_array($row) ? 'found' : null;
            });
            self::assertNull($found, 'Missing: nothing to write, so no matched attempt is issued.');
            self::assertFalse($this->lockFree(), 'The resource is still held.');
            $scope->hostWork(fn(PDO $raw) => $this->releaseOn($raw));

            return 'no write';
        });

        self::assertSame('no write', $payload, 'The payload returns after the proven handback.');
        self::assertTrue($this->lockFree());
        self::assertFalse($owner->isStopped());
        self::assertFalse($pdo->inTransaction());
        self::assertSame(['7', '7'], [$this->stored('v', 1), $this->stored('v', 2)]);
    }

    /** @return iterable<string, array{bool}> */
    public static function rootReleases(): iterable
    {
        yield 'control: the release succeeds' => [false];
        yield 'the release throws first' => [true];
    }

    /**
     * Lead R9 F143-08 (3), native root (the retained reference is SEEDED into the actual root frame): after a confirmed
     * COMMIT and handback, the root lets go of what its frame retained only then. During that release settlement() and
     * failureOf($known), read directly, stay null while transactionOutcome() is live and Committed; afterwards there is
     * one receipt, and when the release threw the known Throwable first, it is the exact escaping Throwable that
     * failureOf() maps to that receipt. The commit stands.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('rootReleases')]
    public function testARootReleasesItsFrameOnlyAfterItsCommitAndPublishesOneReceiptForTheExactFirst(bool $throws): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $registration = (\Closure::bind(static fn(Owner $bound): ?\Maatify\PhpPersistence\Transaction\Repository\MatchedMutationOwnerRegistration => $bound->registration, null, Owner::class))($owner);
        self::assertNotNull($registration);
        $root = $owner->newTransaction();
        $log = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\CompositeCallCounter();
        $escaped = null;
        $payload = null;
        $known = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DuplicateFirst('release failed');
        try {
            $payload = $root->run(function (Owner $context) use ($pdo, $registration, $root, $log, $throws, $known): string {
                self::assertTrue($context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 41]));
                $frame = \Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim::currentFrame($pdo, $registration);
                self::assertNotNull($frame);
                $frame->candidate = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe('held', $log, static function () use ($root, $log, $throws, $known): void {
                    $log->events[] = 'during: settlement ' . ($root->settlement() === null ? 'withheld' : 'visible')
                        . ', failureOf ' . ($root->failureOf($known) === null ? 'withheld' : 'visible')
                        . ', outcome ' . ($root->transactionOutcome()->name ?? 'none');
                    if ($throws) {
                        throw $known;
                    }
                });

                return 'payload';
            });
        } catch (Throwable $caught) {
            $escaped = $caught;
        }

        self::assertSame(['destroyed:held', 'during: settlement withheld, failureOf withheld, outcome Committed'], $log->events);
        $settlement = $root->settlement();
        self::assertNotNull($settlement, 'One receipt after the call.');
        self::assertSame(\Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum::Committed, $settlement->transactionOutcome);
        self::assertSame(\Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum::Committed, $root->transactionOutcome());
        self::assertSame('41', $this->stored('v', 1), 'The commit stands.');
        if ($throws) {
            self::assertSame($known, $escaped, 'The release failure escapes itself.');
            self::assertNull($escaped->getPrevious());
            self::assertSame($settlement, $root->failureOf($known), 'The receipt maps the exact first.');
            self::assertNull($payload);
        } else {
            self::assertNull($escaped);
            self::assertSame('payload', $payload);
        }
        self::assertSame($settlement, $root->settlement(), 'Immutable.');
    }

    /**
     * Lead R10 F143-08 (2), native root (the retained reference and the object payload are SEEDED into / returned by
     * the actual root): the release throws first after a confirmed COMMIT, then the library lets go of the withheld
     * object payload. During both, settlement() is still withheld and transactionOutcome() is Committed; only after the
     * call does the one receipt appear and map the exact escaping release Throwable. The payload's own destruction
     * failure escapes nothing.
     */
    public function testARootWithholdsItsReceiptWhileItLetsGoOfAWithheldObjectPayload(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $registration = (\Closure::bind(static fn(Owner $bound): ?\Maatify\PhpPersistence\Transaction\Repository\MatchedMutationOwnerRegistration => $bound->registration, null, Owner::class))($owner);
        self::assertNotNull($registration);
        $root = $owner->newTransaction();
        $log = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\CompositeCallCounter();
        $observe = static function (string $at) use ($root, $log): void {
            $log->events[] = $at . ': settlement ' . ($root->settlement() === null ? 'withheld' : 'visible')
                . ', outcome ' . ($root->transactionOutcome()->name ?? 'none');
        };
        $escaped = null;
        try {
            $root->run(function (Owner $context) use ($pdo, $registration, $log, $observe): \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe {
                self::assertTrue($context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 43]));
                $frame = \Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim::currentFrame($pdo, $registration);
                self::assertNotNull($frame);
                $frame->candidate = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe('held', $log, static function () use ($observe): void {
                    $observe('release');

                    throw new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DuplicateFirst('release failed');
                });

                return new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe('payload', $log, static function () use ($observe): void {
                    $observe('payload');

                    throw new LogicException('payload destruction failed');
                });
            });
        } catch (Throwable $caught) {
            $escaped = $caught;
        }

        self::assertSame([
            'destroyed:held',
            'release: settlement withheld, outcome Committed',
            'destroyed:payload',
            'payload: settlement withheld, outcome Committed',
        ], $log->events);
        self::assertInstanceOf(\Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DuplicateFirst::class, $escaped);
        self::assertNull($escaped->getPrevious());
        $settlement = $root->settlement();
        self::assertNotNull($settlement);
        self::assertSame(Outcome::Committed, $settlement->transactionOutcome);
        self::assertSame($settlement, $root->failureOf($escaped), 'The receipt maps the exact first.');
        self::assertSame('43', $this->stored('v', 1), 'The commit stands.');
    }

    /**
     * Lead R10 F143-08 (2), native root (retained references and the object payload SEEDED / returned as above): the
     * root runs in a Fiber that is suspended inside its frame release after a confirmed COMMIT and then abandoned.
     * While suspended the receipt stays withheld with the outcome Committed; the unwinding lets go of what is left and
     * of the withheld payload under control, still before the receipt appears; then there is one receipt, Committed,
     * mapping no invented Throwable. The commit stands.
     */
    public function testARootFiberAbandonedInsideItsFrameReleaseAfterItsCommitPublishesOneReceipt(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $registration = (\Closure::bind(static fn(Owner $bound): ?\Maatify\PhpPersistence\Transaction\Repository\MatchedMutationOwnerRegistration => $bound->registration, null, Owner::class))($owner);
        self::assertNotNull($registration);
        $root = $owner->newTransaction();
        $log = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\CompositeCallCounter();
        $observe = static function (string $at) use ($root, $log): void {
            $log->events[] = $at . ': settlement ' . ($root->settlement() === null ? 'withheld' : 'visible')
                . ', outcome ' . ($root->transactionOutcome()->name ?? 'none');
        };
        $fiber = new \Fiber(function () use ($root, $pdo, $registration, $log, $observe): void {
            $root->run(function (Owner $context) use ($pdo, $registration, $log, $observe): \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe {
                self::assertTrue($context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 44]));
                $frame = \Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim::currentFrame($pdo, $registration);
                self::assertNotNull($frame);
                $frame->candidate = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe('suspending', $log, static function () use ($observe): void {
                    $observe('release');
                    \Fiber::suspend('inside the release');
                });
                $frame->secondary = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe('rest', $log, static function () use ($observe): void {
                    $observe('rest');

                    throw new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DuplicateFirst('rest failed');
                });

                return new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe('payload', $log, static function () use ($observe): void {
                    $observe('payload');

                    throw new LogicException('payload destruction failed');
                });
            });
        });
        self::assertSame('inside the release', $fiber->start());
        $whileSuspended = $root->settlement();
        self::assertNull($whileSuspended, 'Withheld while the call is suspended.');
        self::assertSame(Outcome::Committed, $root->transactionOutcome());
        $abandon = static function () use (&$fiber): void {
            $fiber = null;
            gc_collect_cycles();
        };
        $escaped = null;
        try {
            $abandon();
        } catch (Throwable $caught) {
            $escaped = $caught;
        }

        self::assertNull($escaped, 'Nothing escapes the unwinding.');
        self::assertSame([
            'destroyed:suspending',
            'release: settlement withheld, outcome Committed',
            'destroyed:rest',
            'rest: settlement withheld, outcome Committed',
            'destroyed:payload',
            'payload: settlement withheld, outcome Committed',
        ], $log->events);
        $settlement = $root->settlement();
        self::assertNotNull($settlement, 'One receipt once the abandoned call has unwound.');
        self::assertSame(Outcome::Committed, $settlement->transactionOutcome);
        self::assertNull($root->failureOf(new LogicException('any')), 'No invented first failure.');
        self::assertSame($settlement, $root->settlement(), 'Immutable.');
        self::assertSame('44', $this->stored('v', 1), 'The commit stands.');
    }

    /**
     * Lead R11 F143-08 (1), native root (the retained reference and the object payload are SEEDED into / returned by
     * the actual root; COMMIT and handback actual): after the confirmed COMMIT the frame release throws a known
     * Throwable first, and the first suspension happens while the library lets go of the withheld payload inside that
     * cleanup; the Fiber is then abandoned. During the release, the payload release and the suspension, settlement()
     * and failureOf($known) read directly stay null while transactionOutcome() is Committed; once the call has unwound
     * there is one receipt, Committed, that failureOf($known) maps by identity. The commit stands.
     */
    public function testARootAbandonedWhileItLetsGoOfItsWithheldPayloadAfterAFailedReleasePublishesOneReceipt(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $registration = (\Closure::bind(static fn(Owner $bound): ?\Maatify\PhpPersistence\Transaction\Repository\MatchedMutationOwnerRegistration => $bound->registration, null, Owner::class))($owner);
        self::assertNotNull($registration);
        $root = $owner->newTransaction();
        $log = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\CompositeCallCounter();
        $known = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DuplicateFirst('release failed');
        $observe = static function (string $at) use ($root, $log, $known): void {
            $log->events[] = $at . ': settlement ' . ($root->settlement() === null ? 'withheld' : 'visible')
                . ', failureOf ' . ($root->failureOf($known) === null ? 'withheld' : 'visible')
                . ', outcome ' . ($root->transactionOutcome()->name ?? 'none');
        };
        $fiber = new \Fiber(function () use ($root, $pdo, $registration, $log, $observe, $known): void {
            $root->run(function (Owner $context) use ($pdo, $registration, $log, $observe, $known): \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe {
                self::assertTrue($context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 45]));
                $frame = \Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim::currentFrame($pdo, $registration);
                self::assertNotNull($frame);
                $frame->candidate = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe('held', $log, static function () use ($observe, $known): void {
                    $observe('release');

                    throw $known;
                });

                return new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe('payload', $log, static function () use ($observe): void {
                    $observe('payload');
                    \Fiber::suspend('inside the payload release');
                });
            });
        });
        self::assertSame('inside the payload release', $fiber->start());
        $observe('suspended');
        $abandon = static function () use (&$fiber): void {
            $fiber = null;
            gc_collect_cycles();
        };
        $escaped = null;
        try {
            $abandon();
        } catch (Throwable $caught) {
            $escaped = $caught;
        }

        self::assertNull($escaped, 'Nothing escapes the unwinding.');
        self::assertSame([
            'destroyed:held',
            'release: settlement withheld, failureOf withheld, outcome Committed',
            'destroyed:payload',
            'payload: settlement withheld, failureOf withheld, outcome Committed',
            'suspended: settlement withheld, failureOf withheld, outcome Committed',
        ], $log->events);
        $settlement = $root->settlement();
        self::assertNotNull($settlement, 'One receipt once the abandoned call has unwound.');
        self::assertSame(Outcome::Committed, $settlement->transactionOutcome);
        self::assertSame(Outcome::Committed, $root->transactionOutcome());
        self::assertSame($settlement, $root->failureOf($known), 'The proven first release failure, by identity.');
        self::assertSame($settlement, $root->settlement(), 'Immutable.');
        self::assertSame('45', $this->stored('v', 1), 'The commit stands.');
    }

    /** @return iterable<string, array{bool}> */
    public static function failedRootEnds(): iterable
    {
        yield 'control: the cleanup continues' => [false];
        yield 'the first suspension is in the failure cleanup, then abandoned' => [true];
    }

    /**
     * Lead R11/R12 F143-08 (2), native root (retained references and the object payload SEEDED / returned; the stop
     * and the fence actual): the callback writes, records a composite stop with a known primary and returns a payload.
     * The engine finds its gate closed and sends neither COMMIT nor ROLLBACK, so the transaction outcome is Unknown and
     * the host action StopAndReconcileConnection, with the write unsettled; the root withholds the payload. In the
     * interrupted case the first suspension happens inside the failure cleanup's own release and the Fiber is
     * abandoned; the unwinding still lets go of the rest and of the payload, and only then does the one receipt appear,
     * mapping the known primary by identity. During the release (and the suspension) settlement() and failureOf() read
     * directly stay null while transactionOutcome() is Unknown. The continuing case is the control. Another connection
     * does not see the unsettled write when measured, and the stop stays; the SQL boundary after a stop is proven by
     * the command-log witness in this file.
     */
    #[DataProvider('failedRootEnds')]
    public function testAFailedRootLetsGoOfTheRestAndItsWithheldPayloadBeforeItsReceiptEvenWhenAbandoned(bool $interrupt): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $registration = (\Closure::bind(static fn(Owner $bound): ?\Maatify\PhpPersistence\Transaction\Repository\MatchedMutationOwnerRegistration => $bound->registration, null, Owner::class))($owner);
        self::assertNotNull($registration);
        $root = $owner->newTransaction();
        $log = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\CompositeCallCounter();
        $primary = new LogicException('primary');
        $observe = static function (string $at) use ($root, $log, $primary): void {
            $log->events[] = $at . ': settlement ' . ($root->settlement() === null ? 'withheld' : 'visible')
                . ', failureOf ' . ($root->failureOf($primary) === null ? 'withheld' : 'visible')
                . ', outcome ' . ($root->transactionOutcome()->name ?? 'none');
        };
        $call = function () use ($root, $pdo, $registration, $log, $observe, $primary, $interrupt): void {
            $root->run(function (Owner $context) use ($pdo, $registration, $log, $observe, $primary, $interrupt): \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe {
                self::assertTrue($context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 46]));
                $context->stopAfterCompositeFailure($primary);
                $frame = \Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim::currentFrame($pdo, $registration);
                self::assertNotNull($frame);
                $frame->candidate = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe('first held', $log, static function () use ($observe, $interrupt): void {
                    $observe('release');
                    if ($interrupt) {
                        \Fiber::suspend('inside the failure cleanup');
                    }
                });
                $frame->secondary = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe('rest', $log, static function () use ($observe): void {
                    $observe('rest');

                    throw new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DuplicateFirst('rest failed');
                });

                return new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe('payload', $log, static function () use ($observe): void {
                    $observe('payload');

                    throw new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DuplicateFirst('payload failed');
                });
            });
        };
        $escaped = null;
        if ($interrupt) {
            $fiber = new \Fiber($call);
            self::assertSame('inside the failure cleanup', $fiber->start());
            $observe('suspended');
            $abandon = static function () use (&$fiber): void {
                $fiber = null;
                gc_collect_cycles();
            };
            try {
                $abandon();
            } catch (Throwable $caught) {
                $escaped = $caught;
            }
            self::assertNull($escaped, 'Nothing escapes the unwinding.');
        } else {
            try {
                $call();
            } catch (Throwable $caught) {
                $escaped = $caught;
            }
            self::assertSame($primary, $escaped, 'The known primary escapes unchanged.');
        }

        $during = 'settlement withheld, failureOf withheld, outcome Unknown';
        self::assertSame(array_merge(
            ['destroyed:first held', 'release: ' . $during],
            $interrupt ? ['suspended: ' . $during] : [],
            ['destroyed:rest', 'rest: ' . $during, 'destroyed:payload', 'payload: ' . $during],
        ), $log->events, 'The rest and the withheld payload, then the receipt.');
        $settlement = $root->settlement();
        self::assertNotNull($settlement, 'One receipt after the call, continued or unwound.');
        self::assertSame(Outcome::Unknown, $settlement->transactionOutcome, 'Not confirmed either way: no COMMIT or ROLLBACK was sent after the stop.');
        self::assertSame(Outcome::Unknown, $root->transactionOutcome());
        self::assertSame(HostAction::StopAndReconcileConnection, $settlement->hostAction);
        self::assertSame($settlement, $root->failureOf($primary), 'The proven primary, by identity.');
        self::assertSame($settlement, $root->settlement(), 'Immutable.');
        self::assertTrue($owner->isStopped(), 'The stop stays.');
        self::assertSame('7', $this->stored('v', 1), 'The unsettled write is not visible to another connection at the time of measuring.');
    }

    /** @return iterable<string, array{bool}> */
    public static function translatedEnds(): iterable
    {
        yield 'Basic scope' => [false];
        yield 'root transaction' => [true];
    }

    /**
     * Lead R8 F143-08 (c), native: the reported primary is held only by the frame, its destruction throws, and the Host
     * escapes its own translation. Ending the frame lets go of the primary under the library's control: the translation
     * escapes unchanged (no destruction failure in front of it), the stop stays and the destruction did run.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('translatedEnds')]
    public function testAFrameEndingWhileATranslationEscapesNeverLetsTheHeldPrimaryDestructionReplaceIt(bool $root): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $log = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\CompositeCallCounter();
        $work = static function (Owner $context) use ($log): never {
            $context->stopAfterCompositeFailure(new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DestructionProbe('reported primary', $log, static function (): void {
                throw new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\DuplicateFirst('destruction failed');
            }));

            throw new RuntimeException('the Host translation');
        };
        $transaction = $root ? $owner->newTransaction() : null;
        $escaped = null;
        try {
            $transaction === null ? $owner->scope($work) : $transaction->run($work);
        } catch (Throwable $caught) {
            $escaped = $caught;
        }

        self::assertInstanceOf(RuntimeException::class, $escaped);
        self::assertSame('the Host translation', $escaped->getMessage(), 'The Host translation escapes unchanged.');
        self::assertNull($escaped->getPrevious(), 'No destruction failure was chained in front of it.');
        self::assertSame(['destroyed:reported primary'], $log->events, 'The frame let go of the primary when it ended.');
        self::assertTrue($owner->isStopped(), 'The sticky stop stays.');
        if ($transaction !== null) {
            self::assertNotNull($transaction->failureOf($escaped), 'The root receipt maps the escaping Throwable.');
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function contradictions(): iterable
    {
        yield 'Basic scope: expected idle, a raw alias opened a transaction' => [false];
        yield 'scope inside a root: expected active, a raw alias ended the root transaction' => [true];
    }

    /**
     * Lead R2 F143-02, native: the same verified session, but its positively observed activity contradicts the
     * already qualified enclosing frame. The next operation's admission reads it; that is a loss of the enclosing
     * resource (DiscardRequired, retired), never an ordinary NoAccess refusal, and nothing further runs on it.
     */
    #[DataProvider('contradictions')]
    public function testAnOperationThatObservesContradictedExpectedActivityFencesItsEnclosingScope(bool $insideRoot): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $failed = null;
        $first = null;
        $refused = null;
        $calls = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\CompositeCallCounter();
        $ledger = new CompositeLedger();
        $body = function (Owner $scope) use ($pdo, $insideRoot, &$failed, &$first, &$refused, $calls, $ledger): string {
            $this->acquire($scope);
            // Host misuse outside hostWork: the raw alias changes only the transaction state.
            $pdo->exec($insideRoot ? 'COMMIT' : 'START TRANSACTION');
            $failed = $scope->newAttempt();
            try {
                $failed->runByIdentity($pdo, $this->plan(), 2, ['v' => 9]);
            } catch (Throwable $caught) {
                $first = $caught;
            }
            try {
                $scope->hostWork(static function () use ($calls): void {
                    ++$calls->calls;
                });
            } catch (Throwable $caught) {
                $refused = $caught;
            }
            $scope->stopAfterCompositeFailure($first ?? new RuntimeException('missing'), static function () use ($calls): void {
                ++$calls->calls;
            });
            $ledger->questions = $this->questions($pdo);

            return 'payload';
        };
        $escaped = null;
        try {
            $insideRoot
                ? $owner->newTransaction()->run(static fn(Owner $context): string => $context->scope($body))
                : $owner->scope($body);
        } catch (Throwable $out) {
            $escaped = $out;
        }

        self::assertInstanceOf(\Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException::class, $first);
        self::assertSame($first, $escaped, 'The exact first escapes; no payload and nothing manufactured.');
        self::assertSame(Disposition::DiscardRequired, $failed?->settlement()?->disposition, 'Not the NoAccess of a known refusal.');
        self::assertSame($insideRoot ? MatchedOutcome::HostLost : MatchedOutcome::Unknown, $failed->settlement()->transactionOutcome);
        $evidence = $owner->failureOf($failed, $first);
        self::assertNotNull($evidence);
        self::assertSame([null, null], [$evidence->sqlState, $evidence->driverCode], 'No invented driver evidence.');
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, $refused, 'The next trusted callback is refused.');
        self::assertSame(0, $calls->calls, 'No trusted callback and no cleanup ran.');
        self::assertIsInt($ledger->questions);
        self::assertSame($ledger->questions + 1, $this->questions($pdo), 'No proof, end or other library statement afterwards.');
        self::assertFalse($this->lockFree(), 'The lock stays with the Host session; nothing released it.');
        self::assertSame('7', $this->stored('v', 2), 'No write was sent.');
        self::assertTrue($owner->isStopped());
    }

    /** @return iterable<string, array{string}> */
    public static function drifts(): iterable
    {
        yield 'session setting changed' => ['setting'];
        yield 'raw transaction left open' => ['transaction'];
    }

    #[DataProvider('drifts')]
    public function testAHostWorkThatLeavesAnotherSessionStateFailsItsBoundaryProofAndStops(string $drift): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $escapes = 0;
        $failure = null;
        $reported = new CompositeLedger();
        $cleanups = new \Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\CompositeCallCounter();
        try {
            $owner->scope(function (Owner $context) use ($pdo, $drift, &$failure, $reported, $cleanups): string {
                try {
                    $context->hostWork(static function (PDO $raw) use ($drift): string {
                        $drift === 'setting'
                            ? $raw->exec('SET SESSION unique_checks = 0')
                            : $raw->beginTransaction();

                        return 'host result';
                    });
                } catch (Throwable $caught) {
                    $failure = $caught;
                    // Lead R3 F143-05: the completed proof failure is reported as a consumer would, from the still
                    // current scope; it gets zero cleanup and no lifecycle refusal, and the exact first is rethrown.
                    try {
                        $context->stopAfterCompositeFailure($caught, static function () use ($cleanups): void {
                            ++$cleanups->calls;
                        });
                    } catch (Throwable $refusal) {
                        $cleanups->events[] = $refusal::class;
                    }
                    $reported->questions = $this->questions($pdo);

                    throw $caught;
                }

                return 'payload';
            });
        } catch (Throwable $out) {
            ++$escapes;
            self::assertInstanceOf(\Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException::class, $out, 'The library-detected boundary proof failure.');
            self::assertSame($failure, $out, 'It escapes the scope unchanged.');
        }
        self::assertSame(1, $escapes);
        self::assertSame([], $cleanups->events, 'No manufactured refusal of the report.');
        self::assertSame(0, $cleanups->calls, 'Zero cleanup for a proof failure.');
        self::assertIsInt($reported->questions);
        self::assertSame($reported->questions + 1, $this->questions($pdo), 'No handback proof or other library statement after the report.');
        self::assertTrue($owner->isStopped());
        self::assertSame($drift === 'transaction', $pdo->inTransaction(), 'The library ended nothing: no recovery SQL.');
    }

    public function testAScopeThatReturnsWhileItsHostWorkIsSuspendedReturnsNoPayloadAndSendsNothing(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $holder = new PendingChildHolder();
        $ledger = new CompositeLedger();
        $payload = null;
        $escaped = null;
        try {
            $payload = $owner->scope(function (Owner $context) use ($holder, $ledger): string {
                $this->acquire($context);
                $holder->fiber = new \Fiber(function () use ($context, $ledger): void {
                    $context->hostWork(function (PDO $raw) use ($ledger): void {
                        $ledger->questions = $this->questions($raw);
                        \Fiber::suspend();
                    });
                });
                $holder->fiber->start();

                return 'payload';
            });
        } catch (Throwable $out) {
            $escaped = $out;
        }
        self::assertNull($payload, 'No payload while the trusted Host work is unfinished.');
        self::assertInstanceOf(\Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException::class, $escaped);
        self::assertIsInt($ledger->questions);
        self::assertSame($ledger->questions + 1, $this->questions($pdo), 'Statement ledger: no handback proof, release or other library statement.');
        self::assertTrue($owner->isStopped());
        self::assertFalse($this->lockFree(), 'Nothing released the lock.');
        $holder->fiber = null;
        gc_collect_cycles();
        self::assertTrue($owner->isStopped());
    }

    public function testANonAffirmativeAcquisitionStopsWithZeroCleanupAndTheOtherHolderKeepsTheLock(): void
    {
        $holder = $this->connect();
        $this->scalar($holder, "SELECT GET_LOCK('$this->lock', 0)");
        try {
            $pdo = $this->connection();
            $owner = Owner::strictIdentity($pdo);
            $calls = 0;
            $first = null;
            $escapes = 0;
            try {
                $owner->scope(function (Owner $context) use (&$calls, &$first): void {
                    try {
                        $this->acquire($context); // GET_LOCK answers 0: the trusted callback throws its own failure.
                    } catch (Throwable $primary) {
                        $first = $primary;
                        $context->stopAfterCompositeFailure($primary, static function () use (&$calls): void {
                            ++$calls;
                        });

                        throw $primary;
                    }
                });
            } catch (Throwable $out) {
                ++$escapes;
                self::assertInstanceOf(RuntimeException::class, $out, 'The trusted callback\'s own failure.');
                self::assertSame($first, $out, 'The exact primary escapes.');
            }
            self::assertSame(1, $escapes);
            self::assertSame(0, $calls, 'A hostWork failure never qualifies a cleanup.');
            self::assertTrue($owner->isStopped());
            self::assertSame('0', $this->scalar($this->observer, "SELECT IS_FREE_LOCK('$this->lock')"), 'The other holder still holds its lock.');
        } finally {
            $this->scalar($holder, "SELECT RELEASE_LOCK('$this->lock')");
        }
    }

    /** A stopped owner refuses an attempt issued before the stop, a new attempt, a new scope and a new root. */
    private function assertStoppedOwnerRefusesEverything(Owner $owner, PDO $pdo, Bound $issuedBefore): void
    {
        foreach ([
            fn() => $issuedBefore->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]),
            fn() => $owner->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]),
            static fn() => $owner->scope(static fn(): int => 1),
            static fn() => $owner->newTransaction()->run(static fn(): int => 1),
        ] as $call) {
            try {
                $call();
                self::fail('A stopped connection takes no new work.');
            } catch (InvalidTransactionConfigurationException) {
            }
        }
        self::assertTrue($owner->isStopped());
    }
}
