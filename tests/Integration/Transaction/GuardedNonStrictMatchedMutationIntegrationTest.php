<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use LogicException;
use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException as Failure;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/** Actual production entry point; no scripted PDO, statement class or scratch SQL stands in for the guard. */
final class GuardedNonStrictMatchedMutationIntegrationTest extends IntegrationTestCase
{
    private PDO $observer;
    private string $table;
    /** @var list<PDO> */
    private array $owned = [];

    protected function setUp(): void
    {
        $this->observer = $this->connect();
        $this->table = 'it_guarded_' . bin2hex(random_bytes(5));
        $this->observer->exec('CREATE TABLE `' . $this->table . '` (id INT PRIMARY KEY,v TINYINT NOT NULL,label VARCHAR(4) NOT NULL,amount DECIMAL(4,1) NOT NULL) ENGINE=InnoDB');
        $this->observer->exec("INSERT INTO `$this->table` VALUES (1,7,'abc',1.0),(2,7,'abc',1.0)");
    }

    protected function tearDown(): void
    {
        // Dropping aliases never sends blind outer cleanup on a possibly retired resource.
        while ($this->owned !== []) {
            $last = array_pop($this->owned);
            unset($last);
        }
        $this->observer->exec('DROP TABLE `' . $this->table . '`');
        parent::tearDown();
    }

    /** @param class-string<PDO> $class */
    private function connection(string $class = PDO::class, bool $emulated = false, bool $buffered = true, bool $found = false, int $mode = PDO::ERRMODE_EXCEPTION): PDO
    {
        $dsn = 'mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE') . ';charset=utf8mb4';
        $pdo = new $class($dsn, self::setting('USER'), self::setting('PASSWORD'), [PDO::ATTR_ERRMODE => $mode, PDO::ATTR_EMULATE_PREPARES => $emulated, Mysql::ATTR_USE_BUFFERED_QUERY => $buffered, Mysql::ATTR_FOUND_ROWS => $found, Mysql::ATTR_MULTI_STATEMENTS => false]);
        $pdo->exec("SET SESSION sql_mode = ''");
        $this->owned[] = $pdo;

        return $pdo;
    }

    private function plan(): Plan
    {
        return new Plan(self::setting('DATABASE'), $this->table, ['id' => Domain::integer(0, 999)], ['v', 'label', 'amount']);
    }

    /** @return iterable<string, array{class-string<PDO>, bool, bool, bool, int, string}> */
    public static function profiles(): iterable
    {
        foreach ([PDO::class, Mysql::class] as $class) {
            foreach ([false, true] as $emulated) {
                foreach ([false, true] as $buffered) {
                    foreach ([false, true] as $found) {
                        foreach ([PDO::ERRMODE_EXCEPTION, PDO::ERRMODE_SILENT, PDO::ERRMODE_WARNING] as $mode) {
                            foreach (['owned', 'READ COMMITTED', 'REPEATABLE READ'] as $path) {
                                yield "$class-$emulated-$buffered-$found-$mode-$path" => [$class, $emulated, $buffered, $found, $mode, $path];
                            }
                        }
                    }
                }
            }
        }
    }

    /** @param class-string<PDO> $class */
    #[DataProvider('profiles')]
    public function testRuntimeGuardPreservesMatchNoopAbsenceAndHostOwnership(string $class, bool $emulated, bool $buffered, bool $found, int $mode, string $path): void
    {
        $pdo = $this->connection($class, $emulated, $buffered, $found, $mode);
        if ($path !== 'owned') {
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $path);
            $pdo->beginTransaction();
            $pdo->exec("UPDATE `$this->table` SET v=91 WHERE id=2");
        }
        foreach ([[1, 8, true], [1, 8, true], [999, 9, false]] as [$id, $value, $matched]) {
            $attempt = Attempt::withGuardedNonStrict();
            self::assertSame($matched, $attempt->runByIdentity($pdo, $this->plan(), $id, ['v' => $value]));
            self::assertSame($path === 'owned' ? Disposition::IdleConfirmed : Disposition::HostActiveConfirmed, $attempt->settlement()?->disposition);
            self::assertSame($path !== 'owned', $pdo->inTransaction());
            self::assertSame('8', $this->scalar($pdo, "SELECT v FROM `$this->table` WHERE id=1"), 'The caller sees the matched write, its no-op, and the unchanged target after absence.');
            if (!$matched) {
                foreach ([$pdo, $this->observer] as $reader) {
                    self::assertSame('0', $this->scalar($reader, "SELECT COUNT(*) FROM `$this->table` WHERE id=999"), 'The missing identity remains absent on both connections.');
                }
            }
            self::assertSame($path === 'owned' ? '8' : '7', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=1"));
        }
        if ($path !== 'owned') {
            self::assertSame('91', $this->scalar($pdo, "SELECT v FROM `$this->table` WHERE id=2"));
            self::assertTrue($pdo->rollBack());
            self::assertFalse($pdo->inTransaction());
            self::assertSame('7', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=2"));
            self::assertSame('7', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=1"), 'The pending target write was undone with the prior Host write.');
            self::assertSame('7', $this->scalar($pdo, "SELECT v FROM `$this->table` WHERE id=1"));
        }
        self::assertSame('', $this->scalar($pdo, 'SELECT @@SESSION.sql_mode'));
    }

    /** @return iterable<string, array{array<string, int|string|null>}> */
    public static function invalidAssignments(): iterable
    {
        yield 'range' => [['v' => 128]];
        yield 'length' => [['label' => 'abcdef']];
        yield 'null' => [['v' => null]];
        yield 'type' => [['v' => 'not-a-number']];
    }

    /** @param array<string, int|string|null> $assignment */
    #[DataProvider('invalidAssignments')]
    public function testCountedWriteIsUndoneAndDoesNotInventDriverDiagnostics(array $assignment): void
    {
        $pdo = $this->connection();
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        $pdo->exec("UPDATE `$this->table` SET v=91 WHERE id=2");
        $attempt = Attempt::withGuardedNonStrict();
        try {
            $attempt->runByIdentity($pdo, $this->plan(), 1, $assignment, Ownership::JoinHost);
            self::fail('A counted diagnostic must fail.');
        } catch (Failure $failure) {
            self::assertSame(Stage::Update, $failure->failureStage);
            self::assertNull($failure->sqlState);
            self::assertNull($failure->driverCode);
        }
        self::assertSame(Effect::LocalUndone, $attempt->settlement()?->operationOutcome);
        self::assertSame(Disposition::HostActiveConfirmed, $attempt->settlement()->disposition);
        self::assertSame('7', $this->scalar($pdo, "SELECT v FROM `$this->table` WHERE id=1"));
        self::assertSame('91', $this->scalar($pdo, "SELECT v FROM `$this->table` WHERE id=2"));
        $pdo->rollBack();
    }

    /** @return iterable<string, array{class-string<PDO>, bool, bool}> */
    public static function attributionProfiles(): iterable
    {
        foreach ([PDO::class, Mysql::class] as $class) {
            foreach ([false, true] as $emulated) {
                foreach ([false, true] as $buffered) {
                    yield "$class-$emulated-$buffered" => [$class, $emulated, $buffered];
                }
            }
        }
    }

    /** @param class-string<PDO> $class */
    #[DataProvider('attributionProfiles')]
    public function testStaleDiagnosticsAreNotMisattributedAndHiddenNotesAreNotStrictEmulation(string $class, bool $emulated, bool $buffered): void
    {
        $pdo = $this->connection($class, $emulated, $buffered);
        $pdo->exec("UPDATE `$this->table` SET v=128 WHERE id=2");
        self::assertSame('127', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=2"));
        $attempt = Attempt::withGuardedNonStrict();
        self::assertTrue($attempt->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]));
        self::assertSame(Disposition::IdleConfirmed, $attempt->settlement()?->disposition);
        self::assertSame('8', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=1"));
        $before = $this->scalar($this->observer, "SELECT label FROM `$this->table` WHERE id=1");
        self::assertSame('abc', $before);
        $rejected = Attempt::withGuardedNonStrict();
        try {
            $rejected->runByIdentity($pdo, $this->plan(), 1, ['label' => 'abcdef']);
            self::fail('Every attribution profile must reject an actual counted UPDATE.');
        } catch (Failure $failure) {
            self::assertSame(Stage::Update, $failure->failureStage);
            self::assertNull($failure->sqlState);
            self::assertNull($failure->driverCode);
        }
        $receipt = $rejected->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Effect::RolledBack, $receipt->operationOutcome);
        self::assertSame(Transaction::RolledBack, $receipt->transactionOutcome);
        self::assertSame(Disposition::IdleConfirmed, $receipt->disposition);
        self::assertSame(Stage::Update, $receipt->failureStage);
        self::assertNull($receipt->sqlState);
        self::assertNull($receipt->driverCode);
        self::assertFalse($pdo->inTransaction());
        foreach ([$pdo, $this->observer] as $reader) {
            self::assertSame($before, $this->scalar($reader, "SELECT label FROM `$this->table` WHERE id=1"), 'The counted truncation is undone, not stored.');
            self::assertSame('8', $this->scalar($reader, "SELECT v FROM `$this->table` WHERE id=1"), 'The earlier committed write survives the rejected operation.');
        }
        $pdo->exec('SET SESSION sql_notes=0');
        $rounding = Attempt::withGuardedNonStrict();
        self::assertTrue($rounding->runByIdentity($pdo, $this->plan(), 1, ['amount' => '1.25']));
        self::assertSame(Disposition::IdleConfirmed, $rounding->settlement()?->disposition);
        self::assertSame('1.3', $this->scalar($this->observer, "SELECT amount FROM `$this->table` WHERE id=1"));
    }

    /** @param class-string<PDO> $class */
    #[DataProvider('attributionProfiles')]
    public function testEmptySqlModeWithEmptyStringNullFetchConversionRemainsEligible(string $class, bool $emulated, bool $buffered): void
    {
        $pdo = $this->connection($class, $emulated, $buffered);
        $pdo->setAttribute(PDO::ATTR_ORACLE_NULLS, PDO::NULL_EMPTY_STRING);
        $probe = $pdo->query("SELECT @@SESSION.sql_mode, @@SESSION.sql_mode IS NOT NULL, LENGTH(@@SESSION.sql_mode)");
        self::assertInstanceOf(\PDOStatement::class, $probe);
        self::assertSame([null, 1, 0], $probe->fetch(PDO::FETCH_NUM));
        self::assertTrue($probe->closeCursor());
        foreach ([[1, 8, true], [1, 8, true], [999, 9, false]] as [$id, $value, $matched]) {
            $attempt = Attempt::withGuardedNonStrict();
            self::assertSame($matched, $attempt->runByIdentity($pdo, $this->plan(), $id, ['v' => $value]));
            self::assertSame(Disposition::IdleConfirmed, $attempt->settlement()?->disposition);
            self::assertSame('8', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=1"));
        }
        $bad = Attempt::withGuardedNonStrict();
        try {
            $bad->runByIdentity($pdo, $this->plan(), 1, ['label' => 'abcdef']);
            self::fail('The counted UPDATE must still fail.');
        } catch (Failure $failure) {
            self::assertSame(Stage::Update, $failure->failureStage);
        }
        self::assertSame(Effect::RolledBack, $bad->settlement()?->operationOutcome);
        self::assertSame('abc', $this->scalar($this->observer, "SELECT label FROM `$this->table` WHERE id=1"));
        self::assertSame(PDO::NULL_EMPTY_STRING, $pdo->getAttribute(PDO::ATTR_ORACLE_NULLS));
        $probe = $pdo->query("SELECT @@SESSION.sql_mode, LENGTH(@@SESSION.sql_mode)");
        self::assertInstanceOf(\PDOStatement::class, $probe);
        self::assertSame([null, 0], $probe->fetch(PDO::FETCH_NUM));
        self::assertTrue($probe->closeCursor());
    }

    public function testMaxZeroIsInheritedByAnOrdinaryConnectionAndNoDetailReadIsRequired(): void
    {
        $dsn = 'mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE');
        $admin = new PDO($dsn, 'root', self::setting('ADMIN_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $original = $this->scalar($admin, 'SELECT @@GLOBAL.max_error_count');
        try {
            $admin->exec('SET GLOBAL max_error_count=0');
            $pdo = $this->connection();
            self::assertSame('0', $this->scalar($pdo, 'SELECT @@SESSION.max_error_count'));
            $good = Attempt::withGuardedNonStrict();
            self::assertTrue($good->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]));
            self::assertSame(Disposition::IdleConfirmed, $good->settlement()?->disposition);
            $bad = Attempt::withGuardedNonStrict();
            try {
                $bad->runByIdentity($pdo, $this->plan(), 1, ['label' => 'abcdef']);
                self::fail('Count survives max_error_count=0.');
            } catch (Failure $failure) {
                self::assertNull($failure->sqlState);
                self::assertNull($failure->driverCode);
            }
            self::assertSame(Effect::RolledBack, $bad->settlement()?->operationOutcome);
            self::assertSame(Disposition::IdleConfirmed, $bad->settlement()->disposition);
            self::assertSame('abc', $this->scalar($this->observer, "SELECT label FROM `$this->table` WHERE id=1"));
        } finally {
            $admin->exec('SET GLOBAL max_error_count=' . $original);
        }
    }

    /** Default and strict profiles refuse non-strict sessions; guarded keeps strict-only run(); each profile has its own lifecycle refusal type (the guarded one corrects its unreleased pre-U2 refusal, before its first publication in 1.2.0). */
    public function testDefaultAndStrictProfilesRefuseNonStrictAndEachProfileKeepsItsOwnLifecycleRefusal(): void
    {
        $pdo = $this->connection();
        foreach ([[new Attempt(), false], [Attempt::withLifecycleFailures(), true], [Attempt::withGuardedNonStrict(), true]] as [$attempt, $package]) {
            try {
                $attempt->run($pdo, new SafeMatchedMutationPlan(self::setting('DATABASE'), $this->table, 'id', ['v']), 1, ['v' => 8], Ownership::Owned);
                self::fail('Legacy stays strict-only.');
            } catch (InvalidTransactionConfigurationException) {
                self::assertSame(Disposition::NoAccess, $attempt->settlement()?->disposition);
            }
            $receipt = $attempt->settlement();
            try {
                $attempt->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
                self::fail('Both entries consume the same attempt.');
            } catch (Throwable $refusal) {
                // DEC-049: the default keeps the published LogicException; the guarded profile uses the package refusal.
                self::assertSame($package ? TransactionLifecycleException::class : LogicException::class, $refusal::class);
                self::assertSame($receipt, $attempt->settlement());
            }
        }
        foreach ([new Attempt(), Attempt::withLifecycleFailures()] as $strictOnly) {
            try {
                $strictOnly->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
                self::fail('The default and the strict replacement identity attempts still refuse non-strict.');
            } catch (InvalidTransactionConfigurationException) {
                self::assertSame(Disposition::NoAccess, $strictOnly->settlement()?->disposition);
            }
            self::assertSame('7', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=1"), 'The refused non-strict call changed nothing.');
        }
        $selected = Attempt::withGuardedNonStrict();
        self::assertTrue($selected->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]));
        self::assertSame(Disposition::IdleConfirmed, $selected->settlement()?->disposition);
    }

    public function testStrictWarningsAreAcceptedUnchangedWhileOptInNonStrictCountedRoundingFails(): void
    {
        $pdo = $this->connection();
        foreach ([new Attempt(), Attempt::withGuardedNonStrict()] as $attempt) {
            $pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES'");
            self::assertTrue($attempt->runByIdentity($pdo, $this->plan(), 1, ['amount' => '1.25']));
            self::assertSame(Disposition::IdleConfirmed, $attempt->settlement()?->disposition);
        }
        $pdo->exec("SET SESSION sql_mode=''");
        $pdo->exec('SET SESSION sql_notes=1');
        $attempt = Attempt::withGuardedNonStrict();
        try {
            $attempt->runByIdentity($pdo, $this->plan(), 1, ['amount' => '1.45']);
            self::fail('A valid but counted rounding diagnostic fails only the new non-strict path.');
        } catch (Failure) {
            self::assertSame(Effect::RolledBack, $attempt->settlement()?->operationOutcome);
            self::assertSame(Disposition::IdleConfirmed, $attempt->settlement()->disposition);
        }
        self::assertSame('1.3', $this->scalar($this->observer, "SELECT amount FROM `$this->table` WHERE id=1"));
    }
}
