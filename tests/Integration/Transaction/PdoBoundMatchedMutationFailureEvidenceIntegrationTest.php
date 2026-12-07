<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use ErrorException;
use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO as Evidence;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException as Failure;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt as Bound;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\HostRaisedPdoException;
use PDOException;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * Exact failure evidence and the E1 classification of the bound matched identity attempt (#132 S1-U2) on real
 * engines: a real duplicate key through the actual driver, native and emulated prepares and every PDO error mode,
 * beside the negative classifications that a real server can reach. Sites a real server cannot reach
 * deterministically are covered by the scripted driver of the unit suite.
 */
final class PdoBoundMatchedMutationFailureEvidenceIntegrationTest extends IntegrationTestCase
{
    private PDO $observer;
    private string $table;
    /** @var list<PDO> */
    private array $owned = [];
    /** @var list<string> Server sessions of the fixture's connections that are not yet proven ended. */
    private array $sessions = [];

    protected function setUp(): void
    {
        $this->observer = $this->connect();
        $this->table = 'it_evid_' . bin2hex(random_bytes(5));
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
            $unsettled = array_values(array_filter($this->sessions, fn(string $id): bool => !$this->waitForSessionEnd($id)));
            if ($unsettled === []) {
                $this->observer->exec('DROP TABLE `' . $this->table . '`');
            } else {
                // A session whose end is not proven may still hold locks: send no DDL and leave the table to the disposable database.
                fwrite(STDERR, "Fixture {$this->table} left for the disposable cleanup: a session is not proven ended.\n");
            }
        } catch (Throwable $cleanupFailure) {
            // A secondary cleanup failure is reported, never allowed to hide the test's own failure or to skip the parent cleanup.
            fwrite(STDERR, "Fixture {$this->table} cleanup failed and is left for the disposable cleanup: " . $cleanupFailure::class . "\n");
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Whether the observer positively read that the server ended the session. A failed observer read is no proof and
     * answers false without an exception. The wait is bounded by a number of polls; no absolute duration is claimed.
     */
    private function waitForSessionEnd(string $sessionId): bool
    {
        for ($attempt = 0; $attempt < 30; ++$attempt) {
            gc_collect_cycles();
            try {
                $statement = $this->observer->query('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ' . (int) $sessionId);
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

    /** @param class-string<PDO> $class */
    private function connection(string $class = PDO::class, bool $emulated = false, int $mode = PDO::ERRMODE_EXCEPTION, bool $strict = true, bool $buffered = true): PDO
    {
        $dsn = 'mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE') . ';charset=utf8mb4';
        $pdo = new $class($dsn, self::setting('USER'), self::setting('PASSWORD'), [PDO::ATTR_ERRMODE => $mode, PDO::ATTR_EMULATE_PREPARES => $emulated, Mysql::ATTR_USE_BUFFERED_QUERY => $buffered, Mysql::ATTR_MULTI_STATEMENTS => false]);
        $pdo->exec($strict ? "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'" : "SET SESSION sql_mode = ''");
        $this->owned[] = $pdo;
        $this->sessions[] = $this->scalar($pdo, 'SELECT CONNECTION_ID()'); // Read under the Host's own authority, before any attempt exists.

        return $pdo;
    }

    private function plan(): Plan
    {
        return new Plan(self::setting('DATABASE'), $this->table, ['id' => Domain::integer(0, 999)], ['v', 'label', 'u']);
    }

    /**
     * @param array<string, int|string> $assignments
     *
     * @return array{Bound, Throwable, Evidence}
     */
    private function failing(Owner $owner, PDO $pdo, array $assignments, int $id = 1): array
    {
        $attempt = $owner->newAttempt();
        try {
            $attempt->runByIdentity($pdo, $this->plan(), $id, $assignments);
        } catch (Throwable $first) {
            $evidence = $owner->failureOf($attempt, $first);
            self::assertNotNull($evidence, 'The first failure of this attempt has evidence.');

            return [$attempt, $first, $evidence];
        }
        self::fail('A failure was expected.');
    }

    private function assertRolledBackAndReusable(Owner $owner, PDO $pdo, Bound $attempt, Evidence $evidence): void
    {
        $receipt = $attempt->settlement();
        self::assertNotNull($receipt);
        self::assertSame($receipt, $evidence->settlement, 'The evidence carries the same terminal receipt.');
        self::assertSame(Effect::RolledBack, $receipt->operationOutcome);
        self::assertSame(Transaction::RolledBack, $receipt->transactionOutcome);
        self::assertSame(Disposition::IdleConfirmed, $receipt->disposition);
        self::assertSame('10', $this->scalar($this->observer, "SELECT u FROM `$this->table` WHERE id=1"));
        self::assertFalse($owner->isStopped());
        self::assertTrue($owner->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['u' => 11]));
        $this->observer->exec("UPDATE `$this->table` SET u=10 WHERE id=1");
    }

    /** @return iterable<string, array{class-string<PDO>, bool, int}> */
    public static function profiles(): iterable
    {
        foreach ([PDO::class, Mysql::class] as $class) {
            foreach ([false, true] as $emulated) {
                foreach (['exception' => PDO::ERRMODE_EXCEPTION, 'silent' => PDO::ERRMODE_SILENT, 'warning' => PDO::ERRMODE_WARNING] as $name => $mode) {
                    yield "$class emulated=" . ($emulated ? 'yes' : 'no') . " $name" => [$class, $emulated, $mode];
                }
            }
        }
    }

    /** @param class-string<PDO> $class */
    #[DataProvider('profiles')]
    public function testARealDuplicateKeyIsVerifiedAtTheIntendedUpdateExecute(string $class, bool $emulated, int $mode): void
    {
        $this->assertRealDuplicate($class, $emulated, $mode, true, false);
    }

    /** @return iterable<string, array{class-string<PDO>, bool, int, bool, bool}> A small targeted set, not a product of every option. */
    public static function targetedProfiles(): iterable
    {
        yield 'strict native exception unbuffered' => [PDO::class, false, PDO::ERRMODE_EXCEPTION, false, false];
        yield 'strict emulated warning unbuffered' => [Mysql::class, true, PDO::ERRMODE_WARNING, false, false];
        yield 'guarded non-strict native exception buffered' => [PDO::class, false, PDO::ERRMODE_EXCEPTION, true, true];
        yield 'guarded non-strict native exception unbuffered' => [PDO::class, false, PDO::ERRMODE_EXCEPTION, false, true];
        yield 'guarded non-strict emulated silent unbuffered' => [Mysql::class, true, PDO::ERRMODE_SILENT, false, true];
        yield 'guarded non-strict emulated warning buffered' => [PDO::class, true, PDO::ERRMODE_WARNING, true, true];
    }

    /** @param class-string<PDO> $class */
    #[DataProvider('targetedProfiles')]
    public function testARealDuplicateKeyIsVerifiedOnTheGuardedAndUnbufferedProfiles(string $class, bool $emulated, int $mode, bool $buffered, bool $guarded): void
    {
        $this->assertRealDuplicate($class, $emulated, $mode, $buffered, $guarded);
    }

    /** @param class-string<PDO> $class */
    private function assertRealDuplicate(string $class, bool $emulated, int $mode, bool $buffered, bool $guarded): void
    {
        $pdo = $this->connection($class, $emulated, $mode, !$guarded, $buffered);
        $owner = $guarded ? Owner::guardedNonStrictIdentity($pdo) : Owner::strictIdentity($pdo);
        // A WARNING-mode driver also raises E_WARNING; a handler that returns leaves the returned false in place.
        $previous = $mode === PDO::ERRMODE_WARNING ? set_error_handler(static fn(): bool => true) : null;
        try {
            [$attempt, $first, $evidence] = $this->failing($owner, $pdo, ['u' => 20]);
        } finally {
            if ($mode === PDO::ERRMODE_WARNING) {
                restore_error_handler();
            }
        }
        unset($previous);

        if ($mode === PDO::ERRMODE_EXCEPTION) {
            self::assertInstanceOf(PDOException::class, $first, 'The genuine PDOException escapes unchanged.');
            self::assertSame(Source::ExternalCallThrew, $evidence->source);
        } else {
            self::assertInstanceOf(Failure::class, $first);
            self::assertSame(Source::DriverReturnedFailure, $evidence->source);
        }
        self::assertSame(Site::TargetUpdateExecute, $evidence->site);
        self::assertSame($mode, $evidence->preCallErrorMode);
        self::assertSame('23000', $evidence->sqlState);
        self::assertSame(1062, $evidence->driverCode);
        self::assertTrue($evidence->verifiedTargetExecuteDuplicate);
        self::assertSame(Stage::Update, $evidence->settlement->failureStage);
        $this->assertRolledBackAndReusable($owner, $pdo, $attempt, $evidence);
    }

    public function testASecondaryFailureReadingAHostRaisedDiagnosticNeverReplacesTheExactOriginal(): void
    {
        $pdo = $this->connection(mode: PDO::ERRMODE_WARNING);
        $owner = Owner::strictIdentity($pdo);
        // A Host-raised PDOException subclass whose diagnostic property is unset behind a throwing accessor.
        $hostRaised = new HostRaisedPdoException('Host handler raised its own PDOException subclass.');
        set_error_handler(static function () use ($pdo, $hostRaised): never {
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); // The mode drifts before the catch.

            throw $hostRaised;
        });
        try {
            [$attempt, $first, $evidence] = $this->failing($owner, $pdo, ['u' => 20]);
        } finally {
            restore_error_handler();
        }

        self::assertSame($hostRaised, $first, 'The caller sees the exact original, never the secondary failure.');
        self::assertSame(Source::ExternalCallThrew, $evidence->source);
        self::assertSame(Site::TargetUpdateExecute, $evidence->site);
        self::assertSame(PDO::ERRMODE_WARNING, $evidence->preCallErrorMode);
        self::assertNull($evidence->sqlState);
        self::assertNull($evidence->driverCode);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        $this->assertRolledBackAndReusable($owner, $pdo, $attempt, $evidence);
    }

    /** @return iterable<string, array{string, int|string, string, int}> */
    public static function otherServerFailures(): iterable
    {
        yield 'out of range value' => ['v', 500, '22003', 1264];
        yield 'too long text' => ['label', 'abcdef', '22001', 1406];
    }

    #[DataProvider('otherServerFailures')]
    public function testANonDuplicateServerFailureHasVerifiedCodesButIsNeverTheDuplicateFlag(string $column, int|string $value, string $state, int $code): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        [$attempt, $first, $evidence] = $this->failing($owner, $pdo, [$column => $value]);

        self::assertInstanceOf(PDOException::class, $first);
        self::assertSame(Site::TargetUpdateExecute, $evidence->site);
        self::assertSame([$state, $code], [$evidence->sqlState, $evidence->driverCode]);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        $this->assertRolledBackAndReusable($owner, $pdo, $attempt, $evidence);
    }

    public function testAWarningHandlerThatThrowsKeepsTheThrowableExternalAndNeverAVerifiedConflict(): void
    {
        $pdo = $this->connection(mode: PDO::ERRMODE_WARNING);
        $owner = Owner::strictIdentity($pdo);
        $thrown = null;
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$thrown): never {
            $thrown = new ErrorException($message, 0, $severity, $file, $line);

            throw $thrown;
        });
        try {
            [$attempt, $first, $evidence] = $this->failing($owner, $pdo, ['u' => 20]);
        } finally {
            restore_error_handler();
        }

        self::assertSame($thrown, $first, 'The exact handler Throwable is preserved.');
        self::assertSame(Source::ExternalCallThrew, $evidence->source);
        self::assertSame(Site::TargetUpdateExecute, $evidence->site);
        self::assertSame(PDO::ERRMODE_WARNING, $evidence->preCallErrorMode);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        self::assertNull($evidence->sqlState);
        self::assertNull($evidence->driverCode);
        $this->assertRolledBackAndReusable($owner, $pdo, $attempt, $evidence);
    }

    public function testOnlyTheExactHostRaisedPackageExceptionIsAttributedAndOnlyAfterHandoff(): void
    {
        $pdo = $this->connection(mode: PDO::ERRMODE_WARNING);
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $during = 'not read';
        $thrown = null;
        set_error_handler(static function () use (&$thrown, &$during, $owner, $attempt): never {
            // The library's own exception type, with matching-looking stage and codes, raised by the Host handler.
            $thrown = new Failure('Host handler raised the package exception type.', Stage::Update, '23000', 1062);
            $during = $owner->failureOf($attempt, $thrown); // Reentrant read from inside the run, before any handoff.

            throw $thrown;
        });
        try {
            $attempt->runByIdentity($pdo, $this->plan(), 1, ['u' => 20]);
            self::fail('A failure was expected.');
        } catch (Throwable $first) {
            // Handled below, after the handler is restored.
        } finally {
            restore_error_handler();
        }

        self::assertNull($during, 'Nothing is published while the operation is still running.');
        self::assertSame($thrown, $first);
        $evidence = $owner->failureOf($attempt, $first);
        self::assertNotNull($evidence);
        self::assertSame(Source::ExternalCallThrew, $evidence->source);
        self::assertSame(Site::TargetUpdateExecute, $evidence->site);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        self::assertNull($evidence->sqlState);
        self::assertNull($evidence->driverCode);

        // Another object of the same package type with the same stage and codes is never attributed.
        self::assertInstanceOf(Failure::class, $first);
        $twin = new Failure($first->getMessage(), Stage::Update, '23000', 1062);
        self::assertNull($owner->failureOf($attempt, $twin));

        // A repeated call is refused with the lifecycle refusal, which is never attributed to the first failure.
        try {
            $attempt->runByIdentity($pdo, $this->plan(), 1, ['u' => 20]);
            self::fail('A repeated call must be refused.');
        } catch (TransactionLifecycleException $repeat) {
            self::assertNull($owner->failureOf($attempt, $repeat));
        }
        self::assertSame($evidence, $owner->failureOf($attempt, $first), 'The first record is unchanged by the refusal.');
        self::assertSame($attempt->settlement(), $evidence->settlement);
        $this->assertRolledBackAndReusable($owner, $pdo, $attempt, $evidence);
    }

    /** @return iterable<string, array{bool}> */
    public static function modeChanges(): iterable
    {
        yield 'matching-looking PDOException' => [false];
        yield 'matching-looking PDOException after switching to exception mode' => [true];
    }

    #[DataProvider('modeChanges')]
    public function testAHandlerThatThrowsAMatchingLookingPdoExceptionNeverVerifiesAConflict(bool $switchMode): void
    {
        $pdo = $this->connection(mode: PDO::ERRMODE_WARNING);
        $owner = Owner::strictIdentity($pdo);
        $forged = new PDOException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry');
        $forged->errorInfo = ['23000', 1062, 'Duplicate entry'];
        set_error_handler(static function () use ($pdo, $forged, $switchMode): never {
            if ($switchMode) {
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            }

            throw $forged;
        });
        try {
            [, $first, $evidence] = $this->failing($owner, $pdo, ['u' => 20]);
        } finally {
            restore_error_handler();
        }

        self::assertSame($forged, $first);
        self::assertSame(Source::ExternalCallThrew, $evidence->source);
        self::assertSame(PDO::ERRMODE_WARNING, $evidence->preCallErrorMode, 'The mode actually read before dispatch, not the changed one.');
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        self::assertNull($evidence->sqlState);
        self::assertNull($evidence->driverCode);
    }

    public function testLibraryRefusalsOnARealConnectionNameTheirOwnCheck(): void
    {
        $loose = $this->connection(strict: false);
        $owner = Owner::strictIdentity($loose);
        $attempt = $owner->newAttempt();
        try {
            $attempt->runByIdentity($loose, $this->plan(), 1, ['v' => 8]);
            self::fail('A strict owner refuses a non-strict session.');
        } catch (InvalidTransactionConfigurationException $first) {
            $evidence = $owner->failureOf($attempt, $first);
        }
        self::assertSame(Source::LibraryDetected, $evidence?->source);
        self::assertSame(Site::AdmissionEligibility, $evidence->site);
        self::assertNull($evidence->preCallErrorMode);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        self::assertSame(Disposition::NoAccess, $evidence->settlement->disposition);

        $pdo = $this->connection();
        $second = Owner::strictIdentity($pdo);
        $joining = $second->newAttempt();
        try {
            $joining->runByIdentity($pdo, $this->plan(), 1, ['v' => 8], Ownership::JoinHost);
            self::fail('JoinHost is refused.');
        } catch (InvalidTransactionConfigurationException $refusal) {
            $joinEvidence = $second->failureOf($joining, $refusal);
        }
        self::assertSame(Site::AdmissionValidation, $joinEvidence?->site);
    }

    public function testACountedWarningRefusalSuppliesNoCodes(): void
    {
        $pdo = $this->connection(strict: false);
        $owner = Owner::guardedNonStrictIdentity($pdo);
        $attempt = $owner->newAttempt();
        try {
            $attempt->runByIdentity($pdo, $this->plan(), 1, ['label' => 'abcdef']);
            self::fail('A counted truncation must fail.');
        } catch (Failure $first) {
            $evidence = $owner->failureOf($attempt, $first);
        }
        self::assertSame(Source::LibraryDetected, $evidence?->source);
        self::assertSame(Site::DiagnosticValidation, $evidence->site);
        self::assertNull($evidence->sqlState, 'A count alone supplies no codes.');
        self::assertNull($evidence->driverCode);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
    }

    public function testNormalReturnsAndLaterWorkNeverProduceOrReplaceEvidence(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        [$attempt, $first, $evidence] = $this->failing($owner, $pdo, ['u' => 20]);

        $ok = $owner->newAttempt();
        self::assertTrue($ok->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]));
        self::assertNull($owner->failureOf($ok, $first), 'A different attempt of this owner never matches.');
        self::assertSame($evidence, $owner->failureOf($attempt, $first), 'The historical record survives later successful work.');

        $later = $this->failing($owner, $pdo, ['u' => 20]);
        self::assertSame($evidence, $owner->failureOf($attempt, $first), 'A later failure does not replace the earlier record.');
        self::assertNotSame($evidence, $later[2]);
        self::assertNull($owner->failureOf($attempt, $later[1]));
    }
}
