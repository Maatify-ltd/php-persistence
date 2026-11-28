<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use LogicException;
use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Tests\Integration\Support\AdmissionFixtureConnection;
use Maatify\PhpPersistence\Tests\Integration\Support\AdmissionFixtureStatement;
use Maatify\PhpPersistence\Tests\Integration\Support\PartnerProcess;
use Maatify\PhpPersistence\Transaction\Command\VerifiedTransactionDecisionCommand as Decision;
use Maatify\PhpPersistence\Transaction\Criteria\ProtectedTransactionCommandCatalog as Catalog;
use Maatify\PhpPersistence\Transaction\Criteria\ProtectedTransactionCommandPlan as CommandPlan;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan as MutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Enum\ProtectedTransactionDispositionEnum as CheckoutDisposition;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\ProtectedTransactionException;
use Maatify\PhpPersistence\Transaction\Repository\PdoProtectedTransactionCheckout as ProtectedCheckout;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;
use Maatify\PhpPersistence\Transaction\Repository\PdoVerifiedTransactionCheckout as VerifiedCheckout;
use Maatify\PhpPersistence\Transaction\Repository\VerifiedTransactionCommandsInterface as Commands;
use PDO;
use PDOStatement;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;

/** Verifies admission and cross-API custody on disposable server sessions. */
final class SafeMatchedMutationAdmissionIntegrationTest extends IntegrationTestCase
{
    private PDO $observer;
    private string $table;
    private MutationPlan $plan;
    private Catalog $catalog;

    protected function setUp(): void
    {
        $this->observer = $this->connect();
        $this->table = $this->createTable($this->observer, 'mutation_admission');
        $this->observer->exec("INSERT INTO `{$this->table}` (id, v) VALUES (1, 10), (2, 20)");
        $this->plan = new MutationPlan(self::setting('DATABASE'), $this->table, 'id', ['v']);
        $this->catalog = new Catalog([
            'touch' => new CommandPlan("UPDATE `{$this->table}` SET v = 21 WHERE id = 2", []),
        ]);
    }

    /** @return iterable<string, array{array<int, bool|array{class-string<PDOStatement>}>, bool}> */
    public static function excludedDriverSettings(): iterable
    {
        yield 'emulated prepares' => [[PDO::ATTR_EMULATE_PREPARES => true], false];
        yield 'unbuffered results' => [[Mysql::ATTR_USE_BUFFERED_QUERY => false], false];
        yield 'persistent PDO' => [[PDO::ATTR_PERSISTENT => true], false];
        yield 'custom statement class' => [[PDO::ATTR_STATEMENT_CLASS => [AdmissionFixtureStatement::class]], false];
        yield 'custom connection class' => [[], true];
    }

    /** @param array<int, bool|array{class-string<PDOStatement>}> $overrides */
    #[DataProvider('excludedDriverSettings')]
    public function testExcludedPdoIsRejectedBeforeSqlWithoutChangingHostState(array $overrides, bool $subclass): void
    {
        $pdo = $this->connection(overrides: $overrides, subclass: $subclass);
        self::assertSame($subclass ? AdmissionFixtureConnection::class : PDO::class, $pdo::class);
        foreach ($overrides as $attribute => $value) {
            $actual = $pdo->getAttribute($attribute);
            self::assertSame($value, is_bool($value) ? (bool) $actual : $actual);
        }
        $attributes = self::attributes($pdo);
        $noSql = $this->questions($pdo);

        $this->assertAttemptDenied($pdo, 'An eligible native buffered pdo_mysql connection is required.');
        self::assertSame($noSql + 1, $this->questions($pdo), 'Only the measurement may reach the server.');
        self::assertFalse($pdo->inTransaction());
        self::assertSame($attributes, self::attributes($pdo));

        self::assertTrue($pdo->beginTransaction());
        try {
            self::assertSame(1, $pdo->exec("UPDATE `{$this->table}` SET v = 22 WHERE id = 2"));
            $noSql = $this->questions($pdo);
            // Repeating admission must reach the eligibility guard again. The
            // failed attempt held no authority and released its own claim.
            $this->assertAttemptDenied($pdo, 'An eligible native buffered pdo_mysql connection is required.', Ownership::JoinHost);
            self::assertSame($noSql + 1, $this->questions($pdo));
            self::assertTrue($pdo->inTransaction());
            self::assertSame($attributes, self::attributes($pdo));
            self::assertSame('22', $this->scalar($pdo, "SELECT v FROM `{$this->table}` WHERE id = 2"));
            self::assertSame([10, 20], $this->values($this->observer, $this->table));
        } finally {
            if ($pdo->inTransaction()) {
                self::assertTrue($pdo->rollBack());
            }
        }
        self::assertSame([10, 20], $this->values($pdo, $this->table));
    }

    /** @return iterable<string, array{class-string<VerifiedCheckout|ProtectedCheckout>}> */
    public static function checkouts(): iterable
    {
        yield 'C2' => [VerifiedCheckout::class];
        yield 'Protected' => [ProtectedCheckout::class];
    }

    /** @param class-string<VerifiedCheckout|ProtectedCheckout> $checkoutClass */
    #[DataProvider('checkouts')]
    public function testCheckoutKeepsItsClaimUntilTheSamePdoIsSafelyHandedBack(string $checkoutClass): void
    {
        $pdo = $this->connection();
        $attributes = self::attributes($pdo);
        $noSql = $this->questions($pdo);
        $idle = $checkoutClass::attachExclusive($pdo, $this->catalog);
        $this->assertAllRivalsDenied($pdo);
        // Another rival must still be denied after the first attempt's finally.
        $this->assertAllRivalsDenied($pdo);
        self::assertSame($pdo, $idle->returnForHost());
        self::assertSame($noSql + 1, $this->questions($pdo));

        $checkout = $checkoutClass::attachExclusive($pdo, $this->catalog);
        if ($checkout instanceof VerifiedCheckout) {
            self::assertSame('applied', $checkout->runOwned(function (Commands $commands) use ($pdo): Decision {
                self::assertSame(1, $commands->runRegisteredCommand('touch'));
                // Capture the live PDO alias only for the rival admission
                // check. The actual work still runs through the receiver.
                $this->assertAllRivalsDenied($pdo);

                return Decision::apply('applied');
            }));
        } else {
            $checkout->begin();
            $this->assertAllRivalsDenied($pdo);
            self::assertSame(1, $checkout->runRegisteredCommand('touch'));
            $checkout->commit();
        }
        self::assertSame(CheckoutDisposition::Reusable, $checkout->settlement()?->disposition);
        $this->assertAllRivalsDenied($pdo);
        self::assertSame($pdo, $checkout->returnForHost());
        self::assertFalse($pdo->inTransaction());
        self::assertSame($attributes, self::attributes($pdo));

        $attempt = new Attempt();
        self::assertTrue($attempt->run($pdo, $this->plan, 1, ['v' => 11], Ownership::Owned));
        self::assertSame(Disposition::IdleConfirmed, $attempt->settlement()?->disposition);
        self::assertSame([11, 21], $this->values($this->observer, $this->table));

        // The confirmed matched mutation in turn releases its claim.
        $repeatCheckout = $checkoutClass::attachExclusive($pdo, $this->catalog);
        self::assertSame($pdo, $repeatCheckout->returnForHost());
    }

    /** @param class-string<VerifiedCheckout|ProtectedCheckout> $checkoutClass */
    #[DataProvider('checkouts')]
    public function testCheckoutRetirementFencesAllAliasesWithoutServerCommands(string $checkoutClass): void
    {
        $relay = $this->startRelay('START TRANSACTION READ WRITE', 'prequalification-no-sql');
        $pdo = null;
        try {
            // No session preparation or diagnostic query may reach this relay.
            $pdo = $this->connection(relayPort: $this->relayPort($relay), prepareSession: false);
            $checkout = $checkoutClass::attachExclusive($pdo, $this->catalog);
            $checkout->discardForHost();
            self::assertSame(CheckoutDisposition::DiscardRequired, $checkout->settlement()?->disposition);
            $this->assertAllRivalsDenied($pdo);
            $this->assertAllRivalsDenied($pdo);
            self::assertSame([10, 20], $this->values($this->observer, $this->table));

            $pdo = null;
            self::assertSame('NO SQL BEFORE HANDOFF', $relay->readLine(10.0));
        } finally {
            $pdo = null;
            $relay->stop();
        }
    }

    public function testRivalsCannotInterruptOrReleaseAMatchedMutationClaimWhenStartIsUnconfirmed(): void
    {
        $relay = $this->startRelay('START TRANSACTION READ WRITE', 'before');
        $pdo = null;
        try {
            $pdo = $this->connection(relayPort: $this->relayPort($relay));
            // Both checkouts can claim this object while it is idle and
            // unclaimed. The relay will drop the later START before forwarding.
            $c2 = VerifiedCheckout::attachExclusive($pdo, $this->catalog);
            self::assertSame($pdo, $c2->returnForHost());
            $protected = ProtectedCheckout::attachExclusive($pdo, $this->catalog);
            self::assertSame($pdo, $protected->returnForHost());
            self::assertTrue($pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_WARNING));

            $attempt = new Attempt();
            $primary = new LogicException('The Host stopped on the driver warning.');
            $calls = 0;
            set_error_handler(function () use ($pdo, $attempt, $primary, &$calls): never {
                ++$calls;
                self::assertNull($attempt->settlement());
                self::assertFalse($pdo->inTransaction());
                // Checkout admission requires exception mode. Temporarily
                // restore it in this test-only rival to isolate claim rejection
                // from its other local preconditions while START is unconfirmed.
                self::assertTrue($pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION));
                try {
                    $this->assertAllRivalsDenied($pdo);
                    $this->assertAllRivalsDenied($pdo);
                } finally {
                    self::assertTrue($pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_WARNING));
                }

                throw $primary;
            }, E_WARNING);
            try {
                $attempt->run($pdo, $this->plan, 1, ['v' => 11], Ownership::Owned);
                self::fail('The connection must fail before starting the transaction.');
            } catch (LogicException $caught) {
                self::assertSame($primary, $caught);
            } finally {
                restore_error_handler();
            }

            self::assertSame(1, $calls);
            self::assertSame('COMMAND NOT FORWARDED', $relay->readLine(10.0));
            $receipt = $attempt->settlement();
            self::assertNotNull($receipt);
            self::assertSame(Stage::Begin, $receipt->failureStage);
            self::assertSame(Disposition::DiscardRequired, $receipt->disposition);
            self::assertSame(PDO::ERRMODE_WARNING, $pdo->getAttribute(PDO::ATTR_ERRMODE));

            // ERRMODE is a local driver attribute. No recovery is attempted
            // on the retired PDO, and rival checks must also stay pre-I/O.
            self::assertTrue($pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION));
            $this->assertAllRivalsDenied($pdo);
            $this->assertAllRivalsDenied($pdo);
            self::assertSame([10, 20], $this->values($this->observer, $this->table));
        } finally {
            $pdo = null;
            $relay->stop();
        }
    }

    private function assertAllRivalsDenied(PDO $pdo): void
    {
        $this->assertAttemptDenied($pdo, 'The connection is already claimed or retired.');
        try {
            VerifiedCheckout::attachExclusive($pdo, $this->catalog);
            self::fail('C2 cannot take a PDO already delegated to another owner.');
        } catch (ProtectedTransactionException) {
        }
        try {
            ProtectedCheckout::attachExclusive($pdo, $this->catalog);
            self::fail('Protected cannot take a PDO already delegated to another owner.');
        } catch (ProtectedTransactionException) {
        }
    }

    private function assertAttemptDenied(PDO $pdo, string $message, Ownership $ownership = Ownership::Owned): void
    {
        $attempt = new Attempt();
        try {
            $attempt->run($pdo, $this->plan, 1, ['v' => 99], $ownership);
            self::fail('An ineligible or otherwise delegated PDO cannot be used.');
        } catch (InvalidTransactionConfigurationException $failure) {
            self::assertSame($message, $failure->getMessage());
        }
        $receipt = $attempt->settlement();
        self::assertNotNull($receipt);
        self::assertSame($receipt, $attempt->settlement());
        self::assertSame(Effect::NotRun, $receipt->operationOutcome);
        self::assertSame(Transaction::NotObserved, $receipt->transactionOutcome);
        self::assertSame(Disposition::NoAccess, $receipt->disposition);
        self::assertSame(Stage::Admission, $receipt->failureStage);
        self::assertNull($receipt->sqlState);
        self::assertNull($receipt->driverCode);
    }

    /**
     * @param array<int, bool|array{class-string<PDOStatement>}> $overrides
     */
    private function connection(
        array $overrides = [],
        bool $subclass = false,
        ?string $relayPort = null,
        bool $prepareSession = true,
    ): PDO {
        $options = $overrides + [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_TIMEOUT => 10,
            Mysql::ATTR_MULTI_STATEMENTS => false,
            Mysql::ATTR_USE_BUFFERED_QUERY => true,
        ];
        $host = $relayPort === null ? self::setting('HOST') : '127.0.0.1';
        $dsn = 'mysql:host=' . $host . ';port=' . ($relayPort ?? self::setting('PORT')) . ';dbname=' . self::setting('DATABASE');
        $driver = $subclass ? AdmissionFixtureConnection::class : PDO::class;
        $pdo = new $driver($dsn, self::setting('USER'), self::setting('PASSWORD'), $options);
        if ($prepareSession) {
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
        }

        return $pdo;
    }

    /** @return list<mixed> */
    private static function attributes(PDO $pdo): array
    {
        return [
            $pdo->getAttribute(PDO::ATTR_ERRMODE),
            $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES),
            $pdo->getAttribute(PDO::ATTR_PERSISTENT),
            $pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS),
            $pdo->getAttribute(Mysql::ATTR_USE_BUFFERED_QUERY),
        ];
    }

    private function questions(PDO $pdo): int
    {
        $statement = $pdo->query("SHOW SESSION STATUS LIKE 'Questions'");
        self::assertInstanceOf(PDOStatement::class, $statement);
        $value = $statement->fetchColumn(1);
        self::assertTrue($statement->closeCursor());
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private function startRelay(string $target, string $stage): PartnerProcess
    {
        return PartnerProcess::start([PHP_BINARY, dirname(__DIR__) . '/Support/SnapshotEndResponseProxy.php', $target, $stage]);
    }

    private function relayPort(PartnerProcess $relay): string
    {
        $ready = $relay->readLine(10.0);
        self::assertMatchesRegularExpression('/\AREADY 127\.0\.0\.1:[0-9]+\z/', $ready);

        return substr($ready, strlen('READY 127.0.0.1:'));
    }
}
