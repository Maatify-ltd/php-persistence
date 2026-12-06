<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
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
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Unbound;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PDOException;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/** Actual production entry points on a real engine: the bound attempt over the existing matched engine. */
final class PdoBoundMatchedMutationIntegrationTest extends IntegrationTestCase
{
    private PDO $observer;
    private string $table;
    /** @var list<PDO> */
    private array $owned = [];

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
        $this->observer->exec('DROP TABLE `' . $this->table . '`');
        parent::tearDown();
    }

    /** @param class-string<PDO> $class */
    private function connection(string $class = PDO::class, bool $emulated = false, bool $buffered = true, int $mode = PDO::ERRMODE_EXCEPTION, bool $strict = true): PDO
    {
        $dsn = 'mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE') . ';charset=utf8mb4';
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

    public function testAHandlerThatReentersCannotTakeOrClearTheRunningLease(): void
    {
        $pdo = $this->connection(mode: PDO::ERRMODE_WARNING);
        $owner = Owner::strictIdentity($pdo);
        $first = $owner->newAttempt();
        $second = $owner->newAttempt();
        $seen = [];
        set_error_handler(function (int $level, string $message) use ($first, $second, $pdo, &$seen): bool {
            if ($seen === []) {
                foreach ([$first, $second] as $attempt) {
                    try {
                        $attempt->runByIdentity($pdo, $this->plan(), 1, ['v' => 9]);
                        $seen[] = 'returned';
                    } catch (Throwable $failure) {
                        $seen[] = $failure::class;
                    }
                }
            }

            return true;
        });
        try {
            try {
                // A duplicate unique value fails at execute and raises a warning inside the driver call.
                $first->runByIdentity($pdo, $this->plan(), 1, ['u' => 20]);
                self::fail('The UPDATE must be rejected.');
            } catch (Failure $failure) {
                self::assertSame(Stage::Update, $failure->failureStage);
            }
        } finally {
            restore_error_handler();
        }

        self::assertSame([TransactionLifecycleException::class, InvalidTransactionConfigurationException::class], $seen);
        self::assertSame(Disposition::IdleConfirmed, $first->settlement()?->disposition, 'The running operation settled normally.');
        self::assertSame(Effect::RolledBack, $first->settlement()->operationOutcome);
        self::assertSame(Disposition::NoAccess, $second->settlement()?->disposition, 'The busy refusal has its own receipt.');
        self::assertSame('7', $this->scalar($this->observer, "SELECT v FROM `$this->table` WHERE id=1"), 'Neither reentrant call wrote.');
        self::assertFalse($owner->isStopped());
        self::assertTrue($owner->newAttempt()->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]));
    }

    public function testLostConnectionRetiresStickyAndNothingClearsIt(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $this->observer->exec('KILL ' . $this->scalar($pdo, 'SELECT CONNECTION_ID()'));
        usleep(200_000);

        $attempt = $owner->newAttempt();
        try {
            $attempt->runByIdentity($pdo, $this->plan(), 1, ['v' => 8]);
            self::fail('A killed connection cannot run the window.');
        } catch (Throwable $first) {
            self::assertNotInstanceOf(TransactionLifecycleException::class, $first);
        }
        self::assertSame(Disposition::DiscardRequired, $attempt->settlement()?->disposition, 'An unconfirmed end never reads as clearance.');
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
}
