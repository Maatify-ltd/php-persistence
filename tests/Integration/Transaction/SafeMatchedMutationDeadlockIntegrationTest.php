<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt;
use PDO;
use PDOException;
use PDOStatement;
use Pdo\Mysql;
use Throwable;
use WeakReference;

/** Exercises a real deadlock on a shared session holding the Host's named fallback lock. */
final class SafeMatchedMutationDeadlockIntegrationTest extends DeadlockIntegrationTestCase
{
    public function testRetiredVictimStopsTheHostBeforeAnyOuterRollbackOrNamedLockRelease(): void
    {
        $observer = $this->connect();
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 10,
            Mysql::ATTR_MULTI_STATEMENTS => false,
            Mysql::ATTR_USE_BUFFERED_QUERY => true,
        ];
        $pdo = new PDO(
            'mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT')
                . ';dbname=' . self::setting('DATABASE'),
            self::setting('USER'),
            self::setting('PASSWORD'),
            $options,
        );
        $retiredConnection = WeakReference::create($pdo);
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
        $lockName = 'fixture_matched_fallback_' . bin2hex(random_bytes(6));
        $ownerId = $this->scalar($pdo, 'SELECT CONNECTION_ID()');
        self::assertSame('1', $this->scalar($pdo, "SELECT GET_LOCK('{$lockName}', 0)"));
        self::assertTrue($pdo->beginTransaction());
        $this->insert($pdo, 'prior-host-work');
        $attempt = new PdoSafeMatchedMutationAttempt();
        $plan = new SafeMatchedMutationPlan(self::setting('DATABASE'), $this->deadlockFixtureTable(), 'id', ['payload']);

        try {
            // The current Host has already completed its named-lock
            // acquisition and will retain outer ownership until the receipt.
            $failure = $this->provokeDeadlockUsing(function (int $id) use ($pdo, $attempt, $plan): void {
                if ($id === 1) {
                    $locked = $pdo->prepare($this->lockingReadSql());
                    self::assertInstanceOf(PDOStatement::class, $locked);
                    self::assertTrue($locked->execute(['id' => 1]));
                    self::assertNotFalse($locked->fetchColumn());
                    self::assertTrue($locked->closeCursor());

                    return;
                }
                $this->runThroughFailClosedHostBoundary($pdo, $attempt, $plan);
            });

            self::assertSame(1213, self::driverCode($failure));
            self::assertSame('40001', self::sqlState($failure));
            $receipt = $attempt->settlement();
            self::assertNotNull($receipt);
            self::assertSame(Effect::NoWrite, $receipt->operationOutcome);
            self::assertSame(Transaction::HostLost, $receipt->transactionOutcome);
            self::assertSame(Disposition::DiscardRequired, $receipt->disposition);
            self::assertSame(Stage::Read, $receipt->failureStage);
            self::assertSame(1213, $receipt->driverCode);

            self::assertSame(['ACQUIRED'], $this->partnerReports());
            self::assertSame([], $this->committedPayloads(), 'The server rolled back the Host write.');
            self::assertSame($ownerId, $this->scalar($observer, "SELECT IS_USED_LOCK('{$lockName}')"));
            $quarantined = new PdoSafeMatchedMutationAttempt();
            try {
                $quarantined->run($pdo, $plan, 2, ['payload' => 'must-not-replay'], Ownership::Owned);
                self::fail('The retired PDO was enrolled again.');
            } catch (Throwable $denied) {
                self::assertNotInstanceOf(PDOException::class, $denied);
                self::assertSame(Disposition::NoAccess, $quarantined->settlement()?->disposition);
            }
            self::assertSame($ownerId, $this->scalar($observer, "SELECT IS_USED_LOCK('{$lockName}')"));
        } finally {
            // Exception trace arguments can retain the retired PDO when PHP
            // includes them. Drop both throwables and collect unreachable
            // driver/throwable cycles before observing session destruction.
            unset($failure, $denied);
            $pdo = null;
            gc_collect_cycles();
        }
        self::assertNull($retiredConnection->get());
        self::assertSame('1', $this->scalar($observer, "SELECT GET_LOCK('{$lockName}', 5)"));
        self::assertSame('1', $this->scalar($observer, "SELECT RELEASE_LOCK('{$lockName}')"));
    }

    private function runThroughFailClosedHostBoundary(
        PDO $pdo,
        PdoSafeMatchedMutationAttempt $attempt,
        SafeMatchedMutationPlan $plan,
    ): void {
        try {
            $attempt->run($pdo, $plan, 2, ['payload' => 'must-not-write'], Ownership::JoinHost);
            self::fail('Expected the actual deadlock victim to stop.');
        } catch (PDOException $primary) {
            // The adapter consumes the receipt before the outer owner issues
            // any SQL. A retired session gets neither ROLLBACK nor RELEASE_LOCK.
            self::assertSame(Disposition::DiscardRequired, $attempt->settlement()?->disposition);

            throw $primary;
        }
    }
}
