<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use LogicException;
use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\TraceBoundary;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptConnectionObservationEnum as Observation;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum as HostAction;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum as RootOwnership;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum as Outcome;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationTransaction as Root;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Unbound;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PDOException;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Throwable;

/**
 * Actual production entry points on a real engine for the bound root transaction (#132 S1-U3): a root owning one
 * transaction around sequential child attempts of the same owner. Persisted state is read from a second connection.
 * The loss test uses a real server-side KILL; nothing here is a simulated driver.
 */
final class PdoBoundMatchedMutationTransactionIntegrationTest extends IntegrationTestCase
{
    private PDO $observer;
    private string $table;
    /** @var list<PDO> */
    private array $owned = [];
    /** @var list<string> Server sessions of the fixture's connections that are not yet proven ended. */
    private array $sessions = [];
    private bool $registered = true;
    private bool $created = false;
    private string|false|null $previousIgnoreArgs = null;

    protected function setUp(): void
    {
        $this->observer = $this->connect();
        $this->table = 'it_root_' . bin2hex(random_bytes(5));
        $this->created = $this->observer->exec('CREATE TABLE `' . $this->table . '` (id INT PRIMARY KEY,v TINYINT NOT NULL,u INT NOT NULL,UNIQUE KEY uq (u)) ENGINE=InnoDB') !== false;
        $this->observer->exec("INSERT INTO `$this->table` VALUES (1,7,10),(2,7,20),(3,7,30)");
    }

    protected function tearDown(): void
    {
        try {
            if ($this->previousIgnoreArgs !== null) {
                ini_set('zend.exception_ignore_args', $this->previousIgnoreArgs === false ? '1' : $this->previousIgnoreArgs);
            }
            while ($this->owned !== []) {
                array_pop($this->owned);
            }
            // Dropped only once the fixture was created and every session is proven ended; otherwise left to the disposable database.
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
            $this->sessions[] = RootFixtureCleanup::register($pdo); // Exact session, read under the Host's own authority before any root exists.
        } catch (Throwable $failure) {
            $this->registered = false; // An opened session that could not be recorded: no DDL at teardown.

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

    /** @return iterable<string, array{class-string<PDO>, bool, int, bool}> */
    public static function profiles(): iterable
    {
        foreach ([PDO::class, Mysql::class] as $class) {
            foreach ([[false, PDO::ERRMODE_EXCEPTION], [true, PDO::ERRMODE_SILENT], [false, PDO::ERRMODE_WARNING], [true, PDO::ERRMODE_EXCEPTION]] as [$emulated, $mode]) {
                foreach ([true, false] as $guarded) {
                    yield "$class-$emulated-$mode-" . ($guarded ? 'guarded' : 'strict') => [$class, $emulated, $mode, $guarded];
                }
            }
        }
    }

    /** @param class-string<PDO> $class */
    #[DataProvider('profiles')]
    public function testRootCommitsSequentialChildrenTogetherAndHandsTheConnectionBack(string $class, bool $emulated, int $mode, bool $guarded): void
    {
        $pdo = $this->connection($class, $emulated, $mode, !$guarded);
        $owner = $guarded ? Owner::guardedNonStrictIdentity($pdo) : Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        self::assertSame([null, null], [$root->settlement(), $root->transactionOutcome()]);

        $children = [];
        $inside = [];
        $result = $root->run(function (Owner $context) use ($pdo, $owner, $root, &$children, &$inside): string {
            self::assertSame($owner, $context, 'The issuing owner is passed exactly once.');
            $inside = [$root->settlement(), $root->transactionOutcome(), $pdo->inTransaction()];
            foreach ([[1, 8], [2, 9], [999, 5]] as [$id, $value]) {
                $child = $context->newAttempt();
                $children[] = [$child, $child->runByIdentity($pdo, $this->plan(), $id, ['v' => $value])];
                self::assertSame('7', $this->stored('v', $id === 999 ? 3 : $id), 'Nothing is committed while the root is open.');
            }

            return 'payload';
        });

        self::assertSame('payload', $result);
        self::assertNull($inside[0], 'The receipt is null during the call.');
        self::assertSame(Outcome::Unknown, $inside[1], 'START was dispatched and no end was acknowledged.');
        self::assertTrue($inside[2]);
        self::assertSame([true, true, false], array_column($children, 1));
        foreach ($children as [$child]) {
            self::assertSame(Disposition::HostActiveConfirmed, $child->settlement()?->disposition, 'A child is pending in the host, never committed.');
        }
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame(RootOwnership::Owned, $receipt->ownership);
        self::assertSame(Outcome::Committed, $receipt->transactionOutcome);
        self::assertSame(Outcome::Committed, $root->transactionOutcome());
        self::assertSame(Observation::IdleObserved, $receipt->connectionObservation);
        self::assertSame(HostAction::None, $receipt->hostAction);
        self::assertNull($receipt->failureStage);
        self::assertSame(Disposition::HostActiveConfirmed, $children[0][0]->settlement()?->disposition, 'The child receipt is historical and untouched by the root end.');
        self::assertSame(['8', '9', '7'], [$this->stored('v', 1), $this->stored('v', 2), $this->stored('v', 3)], 'Both children were committed by the one root commit.');
        self::assertFalse($pdo->inTransaction());
        self::assertFalse($owner->isStopped());
        self::assertTrue($owner->newAttempt()->runByIdentity($pdo, $this->plan(), 3, ['v' => 4]), 'The lease was handed back: a standalone Owned attempt works again.');
        self::assertSame('4', $this->stored('v', 3));
        self::assertSame($mode, $pdo->getAttribute(PDO::ATTR_ERRMODE), 'No Host setting was changed.');
    }

    public function testFalseAndNullPayloadsAreNotRollbackCommands(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $falsy = $owner->newTransaction()->run(function (Owner $context) use ($pdo): bool {
            $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);

            return false;
        });
        self::assertSame('8', $this->stored('v', 1));
        $empty = $owner->newTransaction()->run(function (Owner $context) use ($pdo): mixed {
            $context->newAttempt()->runByIdentity($pdo, $this->plan(), 2, ['v' => 8]);

            return null;
        });
        self::assertSame([false, null], [$falsy, $empty]);
        self::assertSame('8', $this->stored('v', 2));
    }

    public function testCallbackFailureRollsEveryChildBackAndKeepsTheExactFirstThrowable(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $boom = new LogicException('host failure');
        $first = null;
        try {
            $root->run(function (Owner $context) use ($pdo, $boom): void {
                $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);

                throw $boom;
            });
        } catch (Throwable $escaped) {
            $first = $escaped;
        }
        self::assertSame($boom, $first, 'The callback failure escapes unchanged.');
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Outcome::RolledBack, $receipt->transactionOutcome);
        self::assertSame(Observation::IdleObserved, $receipt->connectionObservation);
        self::assertSame(HostAction::None, $receipt->hostAction);
        self::assertNull($receipt->failureSqlState, 'No driver code is copied from a Host Throwable.');
        self::assertSame($receipt, $root->failureOf($boom));
        self::assertNull($root->failureOf(new LogicException('host failure')), 'A look-alike is never the first Throwable.');
        self::assertNull($root->failureOf(new TransactionExecutionException('x')));
        self::assertSame('7', $this->stored('v', 1));
        self::assertFalse($owner->isStopped());
        self::assertFalse($pdo->inTransaction());
    }

    public function testAHandledChildFailureWithConfirmedLocalUndoDoesNotPoisonTheRoot(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $caught = null;
        $duplicate = null;
        $failed = null;
        $root->run(function (Owner $context) use ($pdo, &$caught, &$duplicate, &$failed): void {
            $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
            $failed = $context->newAttempt();
            try {
                $failed->runByIdentity($pdo, $this->plan(), 2, ['u' => 30]);
                self::fail('The unique key must reject the UPDATE.');
            } catch (PDOException $error) {
                $caught = $error;
            }
            $duplicate = $context->failureOf($failed, $caught)?->verifiedTargetExecuteDuplicate;
            $context->newAttempt()->runByIdentity($pdo, $this->plan(), 3, ['v' => 6]);
        });

        self::assertInstanceOf(PDOException::class, $caught);
        self::assertTrue($duplicate, 'The child E1 view is preserved unchanged inside a root.');
        self::assertSame(Disposition::HostActiveConfirmed, $failed?->settlement()?->disposition, 'The failed child undid its own work locally.');
        self::assertSame(Outcome::Committed, $root->settlement()?->transactionOutcome);
        self::assertSame(['8', '7', '6'], [$this->stored('v', 1), $this->stored('v', 2), $this->stored('v', 3)]);
        self::assertSame('20', $this->stored('u', 2), 'The rejected UPDATE left no trace.');
        self::assertFalse($owner->isStopped());
    }

    public function testOwnershipRulesInsideAndOutsideTheRoot(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $outside = $owner->newAttempt();
        try {
            $outside->runByIdentity($pdo, $this->plan(), 1, ['v' => 8], Ownership::JoinHost);
            self::fail('JoinHost outside a root is refused.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertSame(Disposition::NoAccess, $outside->settlement()?->disposition);
        }

        $root = $owner->newTransaction();
        $root->run(function (Owner $context) use ($pdo): void {
            $owned = $context->newAttempt();
            try {
                $owned->runByIdentity($pdo, $this->plan(), 1, ['v' => 8], Ownership::Owned);
                self::fail('An explicit Owned child inside a root is refused.');
            } catch (InvalidTransactionConfigurationException) {
                self::assertSame(Disposition::NoAccess, $owned->settlement()?->disposition);
            }
            self::assertTrue($pdo->inTransaction(), 'The refusal touched nothing of the root.');
            self::assertTrue($context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 9], Ownership::JoinHost));
            self::assertTrue($context->newAttempt()->runByIdentity($pdo, $this->plan(), 2, ['v' => 9], null));
        });
        self::assertSame(['9', '9'], [$this->stored('v', 1), $this->stored('v', 2)]);
    }

    public function testRepeatReentryAndUnissuedRootAreRefusedBeforeAnyIo(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $reentry = null;
        $root->run(function () use ($root, &$reentry): void {
            try {
                $root->run(static fn(): null => null);
            } catch (TransactionLifecycleException $refused) {
                $reentry = $refused;
            }
        });
        self::assertInstanceOf(TransactionLifecycleException::class, $reentry);
        self::assertNull($root->failureOf($reentry), 'A refused call is not the root\'s first Throwable.');
        $receipt = $root->settlement();
        try {
            $root->run(static fn(): null => null);
            self::fail('A consumed root cannot run again.');
        } catch (TransactionLifecycleException) {
            self::assertSame($receipt, $root->settlement(), 'A repeated call never replaces the receipt.');
        }
        $raw = (new ReflectionClass(Root::class))->newInstanceWithoutConstructor();
        try {
            $raw->run(static fn(): null => null);
            self::fail('An unissued root is refused.');
        } catch (TransactionLifecycleException) {
            self::assertNull($raw->settlement());
            self::assertNull($raw->transactionOutcome());
        }
    }

    public function testRawActiveTransactionAndForeignClaimsAreRefusedBeforeAnyWrite(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $pdo->beginTransaction();
        $root = $owner->newTransaction();
        try {
            $root->run(static fn(): null => null);
            self::fail('A root never adopts a raw active transaction.');
        } catch (InvalidTransactionConfigurationException $refused) {
            self::assertNotNull($root->failureOf($refused), 'The refusal is the first Throwable of this root.');
        }
        self::assertTrue($pdo->inTransaction(), 'The Host transaction is untouched.');
        self::assertSame(RootOwnership::NotAdmitted, $root->settlement()?->ownership);
        self::assertSame(Outcome::NotStarted, $root->transactionOutcome());
        self::assertSame(HostAction::None, $root->settlement()->hostAction);
        $pdo->rollBack();
        self::assertFalse($owner->isStopped(), 'A known refusal clears only its own lease.');

        $legacyRefused = null;
        $owner->newTransaction()->run(function (Owner $context) use ($pdo, &$legacyRefused): void {
            try {
                (new Unbound())->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
            } catch (Throwable $refused) {
                $legacyRefused = $refused;
            }
            self::assertTrue($pdo->inTransaction());
        });
        self::assertNotNull($legacyRefused, 'A legacy unbound attempt cannot take a connection leased by a root.');
        self::assertSame('7', $this->stored('v', 1));
    }

    public function testATransactionLostInsideTheCallbackNeverCommitsAndStopsTheConnection(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        try {
            $root->run(function (Owner $context) use ($pdo): void {
                $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
                $pdo->exec('ROLLBACK');
            });
            self::fail('A lost transaction must not return a normal payload.');
        } catch (TransactionExecutionException) {
            // Expected: the same session was confirmed without the transaction the root began.
        }
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Outcome::Lost, $receipt->transactionOutcome);
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
        self::assertSame('7', $this->stored('v', 1));
        self::assertTrue($owner->isStopped());
    }

    public function testASwallowedStopNeverCommitsAndEscapesAsTheRecordedCause(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $swallowed = null;
        $session = (int) $this->scalar($pdo, 'SELECT CONNECTION_ID()');
        try {
            $root->run(function (Owner $context) use ($pdo, $session, &$swallowed): string {
                $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
                $this->observer->exec('KILL ' . $session);
                try {
                    $context->newAttempt()->runByIdentity($pdo, $this->plan(), 2, ['v' => 8]);
                } catch (Throwable $child) {
                    $swallowed = $child;
                }

                return 'ignored';
            });
            self::fail('A root whose callback swallowed a stop never returns normally.');
        } catch (Throwable $escaped) {
            self::assertNotNull($swallowed, 'The child failed because the session was really killed.');
            self::assertSame($swallowed, $escaped, 'While the recorded cause is alive, exactly that object escapes.');
        }
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Outcome::Unknown, $receipt->transactionOutcome, 'No end was acknowledged: nothing is claimed.');
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
        self::assertSame('7', $this->stored('v', 1));
        self::assertSame('7', $this->stored('v', 2));
        self::assertTrue($owner->isStopped());
        self::assertSame($receipt, $root->failureOf($escaped));
    }

    /** @return iterable<string, array{callable(): Throwable}> */
    public static function externalHandlerThrowables(): iterable
    {
        yield 'same package type' => [static fn(): Throwable => new TransactionExecutionException('thrown by the Host error handler')];
        $mismatching = static function (): Throwable {
            $external = new PDOException('thrown by the Host error handler');
            $external->errorInfo = ['23000', 1062, 'external, unrelated to the failing call'];

            return $external;
        };
        yield 'mismatching PDOException' => [$mismatching];
    }

    /** @param callable(): Throwable $make */
    #[DataProvider('externalHandlerThrowables')]
    public function testARealWarningModeRootFailureTurnedIntoAnExternalThrowableKeepsItsIdentityAndCopiesNoCodes(callable $make): void
    {
        $pdo = $this->connection(PDO::class, false, PDO::ERRMODE_WARNING);
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $session = (int) $this->scalar($pdo, 'SELECT CONNECTION_ID()');
        $external = $make();
        $handled = 0;
        $handledAtKill = null;
        $childDone = $killAcknowledged = false;
        $origin = null;
        set_error_handler(static function (int $level, string $message) use ($external, &$handled, &$origin): never {
            if ($handled++ === 0) {
                $origin = [$level, $message];
            }

            throw $external;
        });
        try {
            $root->run(function (Owner $context) use ($pdo, $session, &$childDone, &$killAcknowledged, &$handledAtKill, &$handled): string {
                $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
                $childDone = true;
                $handledAtKill = $handled;
                // The session really dies; the first later call is the root's own session confirmation.
                $this->observer->exec('KILL ' . $session);
                $killAcknowledged = true;

                return 'done';
            });
            self::fail('A root whose end call failed never returns normally.');
        } catch (Throwable $escaped) {
            self::assertSame($external, $escaped, 'The exact external object escapes; the root neither wraps nor replaces it.');
        } finally {
            restore_error_handler();
        }

        self::assertTrue($childDone, 'The child completed before the failure.');
        self::assertTrue($killAcknowledged, 'The server acknowledged the KILL before the failure.');
        self::assertSame(0, $handledAtKill, 'No warning had fired before the KILL.');
        self::assertGreaterThanOrEqual(1, $handled);
        self::assertNotNull($origin);
        self::assertSame(E_WARNING, $origin[0], 'The failure is a real native PDO warning in WARNING mode.');
        self::assertStringStartsWith('PDO', $origin[1], 'The warning was raised by the PDO driver itself.');
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Stage::ConfirmBeforeEnd, $receipt->failureStage, 'The first call after the KILL is the session confirmation before the end, not COMMIT; no lost commit reply is claimed.');
        self::assertNotSame(Outcome::Committed, $receipt->transactionOutcome);
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
        self::assertNotSame(1062, $receipt->failureDriverCode, 'No code is copied from the external object.');
        self::assertNotSame('23000', $receipt->failureSqlState, 'No state is copied from the external object.');
        self::assertSame($receipt, $root->failureOf($escaped));
        self::assertSame('7', $this->stored('v', 1), 'Nothing was committed.');
        self::assertTrue($owner->isStopped());
    }

    public function testASwallowedStopEscapesTheExactLiveCauseOrTheDistinctFallbackNeverAFabricatedDriverCause(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $session = (int) $this->scalar($pdo, 'SELECT CONNECTION_ID()');
        $weakPdo = \WeakReference::create($pdo);
        $probe = new \stdClass();
        $probe->weak = null;
        $probe->aliveAtReturn = null;
        $first = null;
        try {
            $root->run(function (Owner $context) use ($pdo, $session, $probe): string {
                $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
                $this->observer->exec('KILL ' . $session);
                try {
                    $context->newAttempt()->runByIdentity($pdo, $this->plan(), 2, ['v' => 8]);
                } catch (Throwable $child) {
                    // Only a weak reference to the actual child failure is kept; nothing retains it strongly.
                    $probe->weak = \WeakReference::create($child);
                }
                unset($child);
                gc_collect_cycles();
                // The liveness of the recorded cause at the moment the callback returns, observed and not inferred.
                $probe->aliveAtReturn = $probe->weak instanceof \WeakReference && $probe->weak->get() !== null;

                return 'ignored';
            });
        } catch (Throwable $escaped) {
            $first = $escaped;
        }
        self::assertNotNull($first, 'A root whose callback swallowed a stop never returns normally.');
        self::assertInstanceOf(\WeakReference::class, $probe->weak, 'The child really failed because the session was killed.');
        $noRetention = !(extension_loaded('xdebug') && str_contains((string) ini_get('xdebug.mode'), 'develop'));
        if ($probe->aliveAtReturn === true) {
            self::assertFalse($noRetention, 'In the qualified no-retention environment the swallowed cause must be collected.');
            self::assertSame($probe->weak->get(), $first, 'While the recorded cause is really alive, exactly that object escapes.');
        } else {
            self::assertNull($probe->weak->get() ?? null, 'The cause was really absent.');
            self::assertInstanceOf(TransactionExecutionException::class, $first);
            self::assertSame('The bound transaction authority was lost during the callback.', $first->getMessage(), 'The fallback is the engine\'s own, distinct from a recorded cause.');
        }
        if ($noRetention) {
            self::assertFalse($probe->aliveAtReturn, 'Qualified run: the cause is actually absent and the fallback escaped.');
        }
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Outcome::Unknown, $receipt->transactionOutcome);
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
        self::assertNull($receipt->failureSqlState, 'Neither a live child failure nor the fallback supplies root driver provenance.');
        self::assertNull($receipt->failureDriverCode);
        self::assertSame($receipt, $root->failureOf($first));
        self::assertSame(['7', '7'], [$this->stored('v', 1), $this->stored('v', 2)], 'Nothing was committed.');
        self::assertTrue($owner->isStopped());

        // The retired root keeps answering after its connection is released: the actual root and exact first are kept,
        // the fixture list, owner and local are dropped.
        unset($pdo, $owner, $escaped);
        $this->owned = [];
        gc_collect_cycles();
        if ($noRetention) {
            self::assertNull($weakPdo->get(), 'Qualified no-retention run: the stopped connection is really collected.');
        }
        self::assertSame($receipt, $root->settlement());
        self::assertSame(Outcome::Unknown, $root->transactionOutcome());
        self::assertSame($receipt, $root->failureOf($first));
        self::assertNull($root->failureOf(new \RuntimeException('twin')), 'A different object is not the first Throwable.');
    }

    public function testATranslatedRootFailureAndTheOriginalChildFailureAreSeparateEvidence(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $seen = new \stdClass();
        $seen->child = null;
        $seen->failure = null;
        $translated = new \RuntimeException('translated by the Host');
        $first = null;
        try {
            $root->run(function (Owner $context) use ($pdo, $translated, $seen): void {
                $context->newAttempt()->runByIdentity($pdo, $this->plan(), 2, ['v' => 9]);
                $child = $context->newAttempt();
                $seen->child = $child;
                try {
                    $child->runByIdentity($pdo, $this->plan(), 1, ['u' => 20]);
                } catch (Throwable $failure) {
                    $seen->failure = $failure;

                    throw $translated;
                }
            });
        } catch (Throwable $escaped) {
            $first = $escaped;
        }
        self::assertSame($translated, $first, 'The exact translated object escapes the root.');
        $child = $seen->child;
        $childFailure = $seen->failure;
        self::assertInstanceOf(\Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt::class, $child);
        self::assertInstanceOf(Throwable::class, $childFailure);
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Outcome::RolledBack, $receipt->transactionOutcome);
        self::assertSame(Observation::IdleObserved, $receipt->connectionObservation);
        self::assertSame(HostAction::None, $receipt->hostAction);
        self::assertSame($receipt, $root->failureOf($translated), 'The root maps only its own first Throwable.');
        self::assertNull($root->failureOf($childFailure), 'The original child failure is not the root\'s first Throwable.');
        $evidence = $owner->failureOf($child, $childFailure);
        self::assertNotNull($evidence, 'The child keeps its own historical evidence for its own failure.');
        self::assertTrue($evidence->verifiedTargetExecuteDuplicate);
        self::assertNull($owner->failureOf($child, $translated), 'The translated object is not the child\'s failure.');
        self::assertSame(['7', '7', '10', '20'], [$this->stored('v', 1), $this->stored('v', 2), $this->stored('u', 1), $this->stored('u', 2)], 'The earlier child was rolled back with the root.');
        self::assertFalse($owner->isStopped());
    }

    public function testANonMatchingChildFailureUnderARootGivesNoDuplicateEvidenceAndKeepsItsOwnLocalUndo(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $seen = new \stdClass();
        $seen->child = null;
        $seen->failure = null;
        $result = $root->run(function (Owner $context) use ($pdo, $seen): string {
            $context->newAttempt()->runByIdentity($pdo, $this->plan(), 2, ['v' => 9]);
            $child = $context->newAttempt();
            $seen->child = $child;
            try {
                // Out of range for TINYINT under a strict session: a real server error that is not a duplicate key.
                $child->runByIdentity($pdo, $this->plan(), 1, ['v' => 1000]);
            } catch (Throwable $failure) {
                $seen->failure = $failure;
            }

            return 'continued';
        });

        $child = $seen->child;
        $childFailure = $seen->failure;
        self::assertInstanceOf(\Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt::class, $child);
        self::assertInstanceOf(Throwable::class, $childFailure, 'The server really rejected the value.');
        $evidence = $owner->failureOf($child, $childFailure);
        self::assertNotNull($evidence);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate, 'A non-duplicate error is never reported as a verified duplicate.');
        self::assertSame('continued', $result);
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Outcome::Committed, $receipt->transactionOutcome, 'A confirmed local undo leaves the root usable.');
        self::assertSame(['7', '9'], [$this->stored('v', 1), $this->stored('v', 2)], 'Only the untouched earlier child persisted.');
        self::assertFalse($owner->isStopped());
    }

    /** @return iterable<string, array{int}> */
    public static function lossModes(): iterable
    {
        yield 'silent' => [PDO::ERRMODE_SILENT];
        yield 'warning' => [PDO::ERRMODE_WARNING];
    }

    #[DataProvider('lossModes')]
    public function testARealKillSwallowedInsideTheCallbackNeverCommitsInSilentAndWarningModesToo(int $mode): void
    {
        $pdo = $this->connection(PDO::class, false, $mode);
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $session = (int) $this->scalar($pdo, 'SELECT CONNECTION_ID()');
        $swallowed = null;
        $warnings = 0;
        set_error_handler(static function () use (&$warnings): bool {
            ++$warnings; // A real native PDO warning, observed and never thrown.

            return true;
        });
        try {
            $root->run(function (Owner $context) use ($pdo, $session, &$swallowed): string {
                $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
                $this->observer->exec('KILL ' . $session);
                try {
                    $context->newAttempt()->runByIdentity($pdo, $this->plan(), 2, ['v' => 8]);
                } catch (Throwable $child) {
                    $swallowed = $child;
                }

                return 'ignored';
            });
            self::fail('A root whose callback swallowed a stop never returns normally.');
        } catch (Throwable $escaped) {
            self::assertNotNull($swallowed, 'The child failed because the session was really killed.');
            self::assertSame($swallowed, $escaped);
        } finally {
            restore_error_handler();
        }
        if ($mode === PDO::ERRMODE_WARNING) {
            self::assertGreaterThanOrEqual(1, $warnings, 'WARNING mode raised a real native warning.');
        } else {
            self::assertSame(0, $warnings, 'SILENT mode raises none.');
        }
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Outcome::Unknown, $receipt->transactionOutcome, 'No acknowledged end: nothing is claimed.');
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
        self::assertSame($receipt, $root->failureOf($escaped));
        self::assertSame(['7', '7'], [$this->stored('v', 1), $this->stored('v', 2)], 'Nothing was committed.');
        self::assertTrue($owner->isStopped());
    }

    /** @return iterable<string, array{bool, int}> */
    public static function unbufferedProfiles(): iterable
    {
        yield 'native prepares, exception' => [false, PDO::ERRMODE_EXCEPTION];
        yield 'emulated prepares, exception' => [true, PDO::ERRMODE_EXCEPTION];
        yield 'native prepares, silent' => [false, PDO::ERRMODE_SILENT];
        yield 'emulated prepares, warning' => [true, PDO::ERRMODE_WARNING];
    }

    #[DataProvider('unbufferedProfiles')]
    public function testAnUnbufferedConnectionCommitsAndRollsBackTheRootOnTheSameProof(bool $emulated, int $mode): void
    {
        $pdo = $this->connection(PDO::class, $emulated, $mode, true, false);
        self::assertFalse($pdo->getAttribute(Mysql::ATTR_USE_BUFFERED_QUERY), 'The connection is really unbuffered.');
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        self::assertTrue($root->run(function (Owner $context) use ($pdo): bool {
            return $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8])
                && $context->newAttempt()->runByIdentity($pdo, $this->plan(), 2, ['v' => 9]);
        }));
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Outcome::Committed, $receipt->transactionOutcome);
        self::assertSame(Observation::IdleObserved, $receipt->connectionObservation);
        self::assertSame(['8', '9'], [$this->stored('v', 1), $this->stored('v', 2)]);

        $failing = $owner->newTransaction();
        $first = new \RuntimeException('rejected');
        $seenFirst = null;
        try {
            $failing->run(function (Owner $context) use ($pdo, $first): void {
                $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 1]);

                throw $first;
            });
        } catch (Throwable $escaped) {
            $seenFirst = $escaped;
        }
        self::assertSame($first, $seenFirst);
        $rolled = $failing->settlement();
        self::assertNotNull($rolled);
        self::assertSame(Outcome::RolledBack, $rolled->transactionOutcome);
        self::assertSame(Observation::IdleObserved, $rolled->connectionObservation);
        self::assertSame(HostAction::None, $rolled->hostAction);
        self::assertSame('8', $this->stored('v', 1), 'The rolled back unit changed nothing.');
        self::assertFalse($pdo->getAttribute(Mysql::ATTR_USE_BUFFERED_QUERY));
        self::assertSame($mode, $pdo->getAttribute(PDO::ATTR_ERRMODE), 'No Host setting was changed.');
    }

    public function testALiveRootReceiptIsNullThenOneImmutableFinalReceiptWithHistoricalFailureOf(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $first = new \RuntimeException('first');
        $live = new \ArrayObject();
        $seenFirst = null;
        try {
            $root->run(function (Owner $context) use ($root, $first, $live): void {
                $live->exchangeArray([$root->settlement(), $root->transactionOutcome(), $root->failureOf($first)]);

                throw $first;
            });
        } catch (Throwable $escaped) {
            $seenFirst = $escaped;
        }
        self::assertSame($first, $seenFirst);
        self::assertSame([null, Outcome::Unknown, null], $live->getArrayCopy(), 'No receipt and no failure mapping exist while the call runs.');
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame($receipt, $root->settlement(), 'One immutable receipt, read without I/O.');
        self::assertSame(Outcome::RolledBack, $root->transactionOutcome());
        self::assertSame($receipt, $root->failureOf($first));
        self::assertNull($root->failureOf(new \RuntimeException('first')), 'A same-type twin is not the first Throwable.');
        self::assertNull($root->failureOf(new \RuntimeException('wrapper', 0, $first)), 'A wrapper is not the first Throwable.');
        self::assertSame($receipt, $root->failureOf($first), 'The historical read answers while everything is still alive.');
    }

    public function testTheHistoricalRootReadsSurviveTheCollectionOfItsConnection(): void
    {
        $pdo = $this->connection();
        $weak = \WeakReference::create($pdo);
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $first = new \RuntimeException('first');
        $seenFirst = null;
        try {
            $root->run(function (Owner $context) use ($pdo, $first): void {
                $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);

                throw $first;
            });
        } catch (Throwable $escaped) {
            $seenFirst = $escaped;
        }
        self::assertSame($first, $seenFirst);
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Outcome::RolledBack, $receipt->transactionOutcome);
        self::assertSame('7', $this->stored('v', 1), 'The unit was rolled back.');

        // Remove every strong reference to the connection: the fixture list, the owner, the local and the Throwable's frames.
        unset($pdo, $owner, $escaped);
        $this->owned = [];
        gc_collect_cycles();

        $noRetention = !(extension_loaded('xdebug') && str_contains((string) ini_get('xdebug.mode'), 'develop'));
        if ($noRetention) {
            self::assertNull($weak->get(), 'Qualified no-retention run: neither the root, its first Throwable nor the registry keeps the connection alive.');
        }
        // The same historical answers, whether or not the connection was collected, with the actual root and first Throwable kept.
        self::assertSame($receipt, $root->settlement());
        self::assertSame($receipt, $root->failureOf($first));
        self::assertSame(Outcome::RolledBack, $root->transactionOutcome());
        self::assertNull($root->failureOf(new \RuntimeException('first')));
    }

    public function testADestroyedSuspendedRootStopsTheConnectionFencesTheLeaseAndCommitsNothing(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $returned = null;
        $earlier = null;
        $fiber = new \Fiber(function () use ($root, $pdo, &$returned, &$earlier): void {
            $root->run(function (Owner $context) use ($pdo, &$returned, &$earlier): void {
                $earlier = $context->newAttempt();
                $returned = $earlier->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
                \Fiber::suspend();
            });
        });
        $fiber->start();
        self::assertTrue($fiber->isSuspended());
        self::assertTrue($returned, 'The write before the suspension really succeeded.');
        self::assertSame(Disposition::HostActiveConfirmed, $earlier?->settlement()?->disposition, 'The earlier child ended with the Host transaction confirmed active.');
        self::assertSame([null, Outcome::Unknown], [$root->settlement(), $root->transactionOutcome()], 'Suspended inside the callback: no receipt, START acknowledged.');
        self::assertSame('7', $this->stored('v', 1), 'The pending write is not visible to another connection.');

        $fiber = null; // The suspended lifecycle is destroyed: only memory-only finalization may run.
        gc_collect_cycles();

        $receipt = $root->settlement();
        self::assertNotNull($receipt, 'The interrupted lifecycle still publishes its terminal receipt.');
        self::assertSame(Outcome::Unknown, $receipt->transactionOutcome, 'No end was acknowledged.');
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
        self::assertNull($receipt->failureSqlState, 'No driver provenance is attributed to an authority loss.');
        self::assertNull($receipt->failureDriverCode);
        self::assertTrue($owner->isStopped(), 'The registry state is stopped.');
        self::assertSame('7', $this->stored('v', 1), 'The write was not committed: a COMMIT would have changed this value, a ROLLBACK would not, so only the absence of a commit is observed here; the scripted ledger test proves no further I/O.');
        $this->assertStoppedOwnerRefusesBoth($owner, $pdo);
        self::assertSame($receipt, $root->settlement(), 'The receipt stays the one immutable receipt.');
    }

    public function testACallbackThatLeavesAChildUnfinishedSendsNothingMoreAndAChildFinalizationNeverReleasesTheRoot(): void
    {
        $pdo = $this->connection(PDO::class, false, PDO::ERRMODE_WARNING);
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $held = new PendingChildHolder();
        $firstEscaped = null;
        // The pending child's own real driver warning suspends its Fiber while it is still pending.
        set_error_handler(static function () use ($held): bool {
            if ($held->fiber instanceof \Fiber && \Fiber::getCurrent() === $held->fiber) {
                \Fiber::suspend();
            }

            return true;
        });
        try {
            $root->run(function (Owner $context) use ($pdo, $held): string {
                // A first child finishes and is pending in the root transaction: an uncommitted write.
                $earlierChild = $context->newAttempt();
                $held->earlierReturned = $earlierChild->runByIdentity($pdo, $this->plan(), 2, ['v' => 9]);
                $held->earlier = $earlierChild;
                $pending = $context->newAttempt();
                $held->child = $pending;
                $fiber = new \Fiber(function () use ($pending, $pdo): void {
                    $pending->runByIdentity($pdo, $this->plan(), 1, ['u' => 20]);
                });
                $held->fiber = $fiber;
                $fiber->start();
                $held->inside = $fiber->isSuspended();

                return 'left unfinished';
            });
        } catch (Throwable $escaped) {
            $firstEscaped = $escaped;
        } finally {
            restore_error_handler();
        }
        self::assertTrue($held->inside, 'The child really was suspended mid-run.');
        self::assertTrue($held->earlierReturned, 'The earlier child write really succeeded before the suspension.');
        self::assertSame(Disposition::HostActiveConfirmed, $held->earlier?->settlement()?->disposition, 'The earlier child ended with the Host transaction confirmed active.');
        self::assertInstanceOf(TransactionExecutionException::class, $firstEscaped, 'A pending child means the root never returns normally; no driver code is fabricated.');
        $child = $held->child;
        self::assertInstanceOf(\Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt::class, $child);
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Outcome::Unknown, $receipt->transactionOutcome, 'No end was sent while a child was pending.');
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
        self::assertNull($receipt->failureSqlState, 'No driver provenance is attributed to an authority loss.');
        self::assertNull($receipt->failureDriverCode);
        self::assertSame($receipt, $root->failureOf($firstEscaped));
        self::assertTrue($owner->isStopped(), 'The registry state is stopped.');
        self::assertSame([null], [$child->settlement()], 'The suspended child has not settled.');
        self::assertSame(['7', '7'], [$this->stored('v', 2), $this->stored('v', 1)], 'The earlier successful child write is absent from another connection: a COMMIT would have changed it, a ROLLBACK would not, so only the absence of a commit is observed; the scripted ledger tests prove no further I/O.');

        // The suspended child is destroyed afterwards: its own finalization may refuse but never releases or clears the root.
        $destroyed = null;
        $destroy = static function () use ($held): void {
            $held->fiber = null;
            gc_collect_cycles();
        };
        try {
            $destroy();
        } catch (Throwable $refused) {
            $destroyed = $refused;
        }
        $childReceipt = $child->settlement();
        self::assertNotNull($childReceipt, 'The child publishes its terminal receipt when its lifecycle ends.');
        self::assertSame(Disposition::DiscardRequired, $childReceipt->disposition, 'An abandoned child grants no clearance.');
        if ($destroyed instanceof Throwable) {
            // An exception that really escaped the abandonment is the memory-gate refusal, never a fabricated driver cause.
            self::assertInstanceOf(MatchedMutationExecutionException::class, $destroyed);
            $evidence = $owner->failureOf($child, $destroyed);
            self::assertNotNull($evidence, 'The exact escaping child first Throwable carries its own historical evidence.');
            self::assertSame($childReceipt, $evidence->settlement, 'The evidence carries the same final receipt the child published.');
            self::assertFalse($evidence->verifiedTargetExecuteDuplicate, 'No duplicate-key evidence is invented for an authority refusal.');
            self::assertNull($evidence->sqlState);
            self::assertNull($evidence->driverCode);
            self::assertNull($owner->failureOf($child, $firstEscaped), 'The root\'s own error is not the child\'s first Throwable.');
            self::assertNull($owner->failureOf($child, new \RuntimeException('twin')), 'A distinct twin is not the child\'s first Throwable.');
        }
        self::assertTrue($owner->isStopped(), 'A child finalization grants no clearance.');
        self::assertSame($receipt, $root->settlement(), 'The root receipt is unchanged by the child finalization.');
        self::assertSame(Outcome::Unknown, $receipt->transactionOutcome);
        $this->assertStoppedOwnerRefusesBoth($owner, $pdo);
        self::assertSame(['7', '7'], [$this->stored('v', 2), $this->stored('v', 1)], 'Still nothing committed.');
    }

    /** A stopped owner refuses a new root and a standalone attempt from memory alone; the new root's refusal carries no driver frame. */
    private function assertStoppedOwnerRefusesBoth(Owner $owner, PDO $pdo): void
    {
        $next = $owner->newTransaction();
        $ran = false;
        try {
            $next->run(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('A stopped connection takes no new root.');
        } catch (InvalidTransactionConfigurationException $refused) {
            self::assertSame([], TraceBoundary::driverFrames($refused));
            self::assertSame($next->settlement(), $next->failureOf($refused));
        }
        self::assertFalse($ran, 'No callback ran.');
        $standalone = $owner->newAttempt();
        try {
            $standalone->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
            self::fail('A stopped connection takes no standalone attempt.');
        } catch (InvalidTransactionConfigurationException $refused) {
            // The call itself passes the Host's connection as an argument, so only the refusal and its evidence are checked here.
            self::assertNotNull($owner->failureOf($standalone, $refused), 'The refused standalone attempt keeps its own historical evidence.');
        }
        self::assertTrue($owner->isStopped(), 'The refusals left the stop in force.');
    }

    /** Enables exception arguments for the trace witnesses; tearDown restores the setting. */
    private function captureArguments(): void
    {
        $this->previousIgnoreArgs ??= ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
    }

    /** Kills the connection's own server session before the root runs, so its admission probe really fails. */
    private function killedConnection(int $mode): PDO
    {
        $this->captureArguments();
        $pdo = $this->connection(PDO::class, false, $mode);
        $this->observer->exec('KILL ' . (int) $this->scalar($pdo, 'SELECT CONNECTION_ID()'));

        return $pdo;
    }

    private function assertAdmissionFailedBeforeAnyStart(Root $root, Owner $owner, bool $ran): void
    {
        self::assertFalse($ran, 'No callback runs for a failed admission.');
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Stage::Admission, $receipt->failureStage);
        self::assertSame(Outcome::NotStarted, $receipt->transactionOutcome, 'No START was dispatched.');
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction, 'An unconfirmed probe stops the connection.');
        self::assertTrue($owner->isStopped());
        self::assertSame('7', $this->stored('v', 1));
    }

    /** Library frames of the whole chain carry no driver object, in the existing detector's sense; args must be captured. */
    private static function assertNoDriverInLibraryFrames(Throwable $failure): void
    {
        self::assertSame('0', ini_get('zend.exception_ignore_args'), 'The witness only means something when arguments are captured.');
        self::assertSame([], TraceBoundary::driverFrames($failure));
    }

    public function testARealProbeFailureInExceptionModeKeepsTheExactPdoExceptionWithItsOwnProvenFacts(): void
    {
        $pdo = $this->killedConnection(PDO::ERRMODE_EXCEPTION);
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $ran = false;
        try {
            $root->run(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('A root whose admission probe failed never runs.');
        } catch (PDOException $driver) {
            $receipt = $root->settlement();
            self::assertNotNull($receipt);
            self::assertSame($receipt, $root->failureOf($driver), 'The exact driver exception is the first Throwable.');
            self::assertNotNull($receipt->failureSqlState, 'The same call proved its own facts under current authority.');
            self::assertSame($driver->errorInfo[0] ?? null, $receipt->failureSqlState);
            self::assertSame($driver->errorInfo[1] ?? null, $receipt->failureDriverCode);
            self::assertNoDriverInLibraryFrames($driver);
        }
        $this->assertAdmissionFailedBeforeAnyStart($root, $owner, $ran);
    }

    public function testALibraryDetectedProbeFailureLeavesAsTransactionExecutionExceptionWithTheCallsFacts(): void
    {
        $pdo = $this->killedConnection(PDO::ERRMODE_SILENT);
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $ran = false;
        try {
            $root->run(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('A root whose admission probe was not acknowledged never runs.');
        } catch (TransactionExecutionException $failure) {
            self::assertSame(TransactionExecutionException::class, $failure::class, 'The matched engine type does not escape the root.');
            self::assertInstanceOf(MatchedMutationExecutionException::class, $failure->getPrevious());
            $receipt = $root->settlement();
            self::assertNotNull($receipt);
            self::assertSame($receipt, $root->failureOf($failure));
            self::assertNotNull($receipt->failureSqlState, 'The probe query that returned false proved its own facts.');
            self::assertNotNull($receipt->failureDriverCode);
            self::assertNoDriverInLibraryFrames($failure);
        }
        $this->assertAdmissionFailedBeforeAnyStart($root, $owner, $ran);
    }

    /** @return iterable<string, array{callable(): Throwable}> */
    public static function externalAdmissionThrowables(): iterable
    {
        yield 'same package type' => [static fn(): Throwable => new TransactionExecutionException('thrown by the Host error handler')];
        yield 'engine Error' => [static fn(): Throwable => new \Error('thrown by the Host error handler')];
        $mismatching = static function (): Throwable {
            $external = new PDOException('thrown by the Host error handler');
            $external->errorInfo = ['23000', 1062, 'external, unrelated to the failing call'];

            return $external;
        };
        yield 'mismatching PDOException' => [$mismatching];
    }

    /** @param callable(): Throwable $make */
    #[DataProvider('externalAdmissionThrowables')]
    public function testAnExternalThrowableOfARealAdmissionWarningKeepsItsIdentityAndCopiesNoCodes(callable $make): void
    {
        $pdo = $this->killedConnection(PDO::ERRMODE_WARNING);
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $external = $make();
        $origin = null;
        set_error_handler(static function (int $level, string $message) use ($external, &$origin): never {
            $origin ??= [$level, $message];

            throw $external;
        });
        $ran = false;
        try {
            $root->run(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('A root whose admission was interrupted never runs.');
        } catch (Throwable $escaped) {
            self::assertSame($external, $escaped, 'The exact external object escapes, never relabelled.');
        } finally {
            restore_error_handler();
        }
        self::assertNotNull($origin);
        self::assertSame(E_WARNING, $origin[0]);
        self::assertStringStartsWith('PDO', $origin[1], 'The interruption is a real PDO warning during the admission probe.');
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame($receipt, $root->failureOf($escaped));
        self::assertNotSame(1062, $receipt->failureDriverCode, 'No code is copied from the external object.');
        self::assertNotSame('23000', $receipt->failureSqlState);
        $this->assertAdmissionFailedBeforeAnyStart($root, $owner, $ran);
    }

    public function testKnownLeaseRefusalsOfARootAreTraceCleanAndTouchNoLeaseOrDriver(): void
    {
        $this->captureArguments();
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $busy = null;
        $nested = $owner->newTransaction();
        $outer = $owner->newTransaction();
        $outer->run(function (Owner $context) use ($pdo, $nested, &$busy): void {
            try {
                $nested->run(static fn(): null => null);
            } catch (InvalidTransactionConfigurationException $refused) {
                $busy = $refused;
            }
            $context->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
        });
        self::assertNotNull($busy, 'A busy connection refuses a second root.');
        self::assertSame([], TraceBoundary::driverFrames($busy));
        self::assertSame($nested->settlement(), $nested->failureOf($busy));
        self::assertSame(RootOwnership::NotAdmitted, $nested->settlement()?->ownership);
        self::assertSame(HostAction::None, $nested->settlement()->hostAction);
        self::assertSame(Outcome::NotStarted, $nested->transactionOutcome());
        self::assertSame(Outcome::Committed, $outer->transactionOutcome(), 'The refusal touched nothing of the running root.');
        self::assertSame('8', $this->stored('v', 1));

        $lostPdo = $this->connection();
        $lostOwner = Owner::strictIdentity($lostPdo);
        try {
            $lostOwner->newTransaction()->run(static function () use ($lostPdo): void {
                $lostPdo->exec('START TRANSACTION');
                $lostPdo->exec('ROLLBACK');
            });
        } catch (Throwable) {
            // The first root ends stopped; only the later refusal is under test.
        }
        self::assertTrue($lostOwner->isStopped());
        $ran = false;
        $retired = $lostOwner->newTransaction();
        try {
            $retired->run(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('A stopped connection refuses a new root.');
        } catch (InvalidTransactionConfigurationException $refused) {
            self::assertSame([], TraceBoundary::driverFrames($refused));
            self::assertSame($retired->settlement(), $retired->failureOf($refused));
        }
        self::assertFalse($ran, 'No callback ran.');
        self::assertSame(HostAction::None, $retired->settlement()?->hostAction);
        self::assertTrue($lostOwner->isStopped(), 'The refusal left the stop in force.');
    }
}
