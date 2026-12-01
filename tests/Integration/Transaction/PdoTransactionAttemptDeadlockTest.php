<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt;
use Throwable;

/**
 * Genuine deadlocks against the transaction attempt: a stale driver state is
 * never an admission, and a deadlock inside the callback keeps the original
 * error while the same idle session is recorded as a lost transaction
 * without any blind end.
 */
final class PdoTransactionAttemptDeadlockTest extends DeadlockIntegrationTestCase
{
    public function testRefreshedTransactionStateIsNotAnAdmission(): void
    {
        $victim = $this->connect();
        self::assertTrue($victim->beginTransaction());
        $this->provokeDeadlockAsVictim($victim);
        self::assertTrue($victim->inTransaction(), 'Precondition: PDO still reports the rolled-back transaction.');
        $attempt = new PdoTransactionAttempt();
        $called = false;

        $failure = $this->thrownBy(static function () use ($attempt, $victim, &$called): void {
            $attempt->run($victim, static function () use (&$called): void {
                $called = true;
            });
        });

        self::assertInstanceOf(TransactionExecutionException::class, $failure);
        self::assertFalse($called);
        self::assertSame([
            'ownership' => 'NOT_ADMITTED',
            'operationOutcome' => 'NOT_RUN',
            'transactionOutcome' => 'NOT_STARTED',
            'connectionObservation' => 'IDLE_OBSERVED',
            'hostAction' => 'RESOLVE_HOST_SCOPE',
            'failureStage' => 'PREFLIGHT',
            'cleanupStatus' => 'NOT_NEEDED',
            'failureSqlState' => null,
            'failureDriverCode' => null,
            'cleanupFailureStage' => null,
            'cleanupSqlState' => null,
            'cleanupDriverCode' => null,
        ], $attempt->settlement()?->jsonSerialize());
        self::assertFalse($victim->inTransaction());
    }

    /** Owned: the server rolled back the whole transaction; the attempt sends no ROLLBACK of its own. */
    public function testOwnedDeadlockInsideTheCallbackKeepsTheErrorAndSendsNoEnd(): void
    {
        $victim = $this->connect();
        $attempt = new PdoTransactionAttempt();
        $deadlock = null;

        $failure = $this->thrownBy(function () use ($attempt, $victim, &$deadlock): void {
            $attempt->run($victim, function () use ($victim, &$deadlock): never {
                $deadlock = $this->provokeDeadlockAsVictim($victim);

                throw $deadlock;
            });
        });

        self::assertSame($deadlock, $failure);
        self::assertSame([
            'ownership' => 'OWNED',
            'operationOutcome' => 'UNKNOWN',
            'transactionOutcome' => 'LOST',
            'connectionObservation' => 'IDLE_OBSERVED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => 'CALLBACK',
            'cleanupStatus' => 'UNCONFIRMED',
            'failureSqlState' => '40001',
            'failureDriverCode' => 1213,
            'cleanupFailureStage' => 'CONFIRM_BEFORE_END',
            'cleanupSqlState' => null,
            'cleanupDriverCode' => null,
        ], $attempt->settlement()?->jsonSerialize());
        self::assertFalse($victim->inTransaction());
    }

    /** Host savepoint: the Host transaction is gone, so the undo fails and the Host resolves its own scope. */
    public function testHostDeadlockInsideTheCallbackResolvesTheHostScope(): void
    {
        $victim = $this->connect();
        self::assertTrue($victim->beginTransaction());
        $attempt = new PdoTransactionAttempt();
        $deadlock = null;

        $failure = $this->thrownBy(function () use ($attempt, $victim, &$deadlock): void {
            $attempt->run($victim, function () use ($victim, &$deadlock): never {
                $deadlock = $this->provokeDeadlockAsVictim($victim);

                throw $deadlock;
            });
        });

        self::assertSame($deadlock, $failure);
        $receipt = $attempt->settlement()?->jsonSerialize();
        self::assertIsArray($receipt);
        self::assertSame([
            'ownership' => 'HOST_SAVEPOINT',
            'operationOutcome' => 'UNKNOWN',
            'transactionOutcome' => 'LOST',
            'connectionObservation' => 'IDLE_OBSERVED',
            'hostAction' => 'RESOLVE_HOST_SCOPE',
            'failureStage' => 'CALLBACK',
            'cleanupStatus' => 'UNCONFIRMED',
            'failureSqlState' => '40001',
            'failureDriverCode' => 1213,
            'cleanupFailureStage' => 'ROLLBACK_TO_SAVEPOINT',
        ], array_slice($receipt, 0, 10));
        self::assertSame(1305, $receipt['cleanupDriverCode'], 'The operation savepoint went with the Host transaction.');
        self::assertFalse($victim->inTransaction());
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
}
