<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PDOStatement;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * A real InnoDB deadlock on the identity path: the Host's transaction is the genuine victim at the locked read, so
 * the server has already ended it. The attempt records the loss, keeps the engine's own code, sends no cleanup and
 * leaves the claim in place, so no entry point can reuse the PDO.
 */
final class SafeMatchedIdentityDeadlockIntegrationTest extends DeadlockIntegrationTestCase
{
    /** @return iterable<string, array{Ownership|null, bool, bool}> */
    public static function victims(): iterable
    {
        foreach (['automatic' => null, 'explicit JoinHost' => Ownership::JoinHost] as $mode => $ownership) {
            yield "$mode, native buffered" => [$ownership, false, true];
            yield "$mode, emulated unbuffered" => [$ownership, true, false];
        }
    }

    #[DataProvider('victims')]
    public function testDeadlockVictimIsRecordedAsLostAndTheClaimStaysSticky(?Ownership $ownership, bool $emulated, bool $buffered): void
    {
        $pdo = new PDO(
            'mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE'),
            self::setting('USER'),
            self::setting('PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => $emulated, PDO::ATTR_TIMEOUT => 10, Mysql::ATTR_MULTI_STATEMENTS => false, Mysql::ATTR_USE_BUFFERED_QUERY => $buffered],
        );
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
        self::assertTrue($pdo->beginTransaction());
        $this->insert($pdo, 'prior-host-work');
        $attempt = new Attempt();
        $plan = new SafeMatchedIdentityMutationPlan(self::setting('DATABASE'), $this->deadlockFixtureTable(), ['id' => Domain::integer(1, 100)], ['payload']);

        try {
            $failure = $this->provokeDeadlockUsing(function (int $id) use ($pdo, $attempt, $plan, $ownership): void {
                if ($id === 1) {
                    $locked = $pdo->prepare($this->lockingReadSql());
                    self::assertInstanceOf(PDOStatement::class, $locked);
                    self::assertTrue($locked->execute(['id' => 1]));
                    self::assertNotFalse($locked->fetchColumn());
                    self::assertTrue($locked->closeCursor());

                    return;
                }
                $attempt->runByIdentity($pdo, $plan, 2, ['payload' => 'must-not-write'], $ownership);
                self::fail('Expected the actual deadlock victim to stop.');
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
            self::assertSame('40001', $receipt->sqlState);

            self::assertSame(['ACQUIRED'], $this->partnerReports());
            self::assertSame([], $this->committedPayloads(), 'The server rolled back the Host write and nothing else was written.');
            self::assertTrue(TransactionConnectionClaim::exists($pdo), 'The retired PDO keeps its claim.');
            foreach ([
                'identity, automatic' => fn() => (new Attempt())->runByIdentity($pdo, $plan, 2, ['payload' => 'must-not-replay']),
                'identity, explicit JoinHost' => fn() => (new Attempt())->runByIdentity($pdo, $plan, 2, ['payload' => 'must-not-replay'], Ownership::JoinHost),
                'published path' => fn() => (new Attempt())->run($pdo, new SafeMatchedMutationPlan(self::setting('DATABASE'), $this->deadlockFixtureTable(), 'id', ['payload']), 2, ['payload' => 'must-not-replay'], Ownership::Owned),
            ] as $label => $followUp) {
                try {
                    $followUp();
                    self::fail("The retired PDO was enrolled again: $label");
                } catch (Throwable $denied) {
                    self::assertInstanceOf(InvalidTransactionConfigurationException::class, $denied, $label);
                }
            }
            self::assertSame([], $this->committedPayloads());
        } finally {
            unset($failure, $denied);
            $pdo = null;
            gc_collect_cycles();
        }
    }
}
