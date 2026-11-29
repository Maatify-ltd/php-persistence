<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Maatify\PhpPersistence\Tests\Support\Transaction\PdoErrors;
use Maatify\PhpPersistence\Tests\Support\Transaction\RetryTransactionPdo;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Repository\OwnedTransactionExecutor;
use Maatify\PhpPersistence\Transaction\Repository\PdoSavepointTransactionRunner;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Decision branches of the explicit pdo_mysql transaction end (DEC-039).
 * Real completion_type behavior is covered by the Integration suite.
 */
final class OwnedTransactionMysqlEndTest extends TestCase
{
    private const COMMIT = 'COMMIT AND NO CHAIN NO RELEASE';
    private const ROLLBACK = 'ROLLBACK AND NO CHAIN NO RELEASE';

    public function testBothRunnersCommitOwnedWorkWithAnExplicitEnd(): void
    {
        foreach ([PdoTransactionRunner::class, PdoSavepointTransactionRunner::class] as $runner) {
            $pdo = self::mysql();

            self::assertSame('result', (new $runner($pdo))->run(static fn(): string => 'result'));
            self::assertSame([self::COMMIT], $pdo->executedStatements);
            self::assertSame(0, $pdo->commitCalls);
            self::assertSame(0, $pdo->rollBackCalls);
            self::assertFalse($pdo->inTransaction());
        }
    }

    public function testCallbackFailureRollsBackExplicitlyAndKeepsItsIdentity(): void
    {
        $pdo = self::mysql();
        $failure = new RuntimeException('callback');

        self::assertSame($failure, self::thrownBy(static fn() => (new PdoTransactionRunner($pdo))->run(
            static fn(): never => throw $failure,
        )));
        self::assertSame([self::ROLLBACK], $pdo->executedStatements);
        self::assertSame(0, $pdo->rollBackCalls);
        self::assertFalse($pdo->inTransaction());
    }

    public function testRollbackFailureNeverReplacesTheCallbackFailure(): void
    {
        $pdo = self::mysql([new PDOException('rollback')]);
        $failure = new RuntimeException('callback');

        self::assertSame($failure, self::thrownBy(static fn() => (new PdoTransactionRunner($pdo))->run(
            static fn(): never => throw $failure,
        )));
        self::assertSame([self::ROLLBACK], $pdo->executedStatements);
    }

    public function testThrownCommitKeepsItsIdentityAfterAnExplicitRollback(): void
    {
        $commitFailure = PdoErrors::driverError('HY000', 2013, 'Lost connection');
        $pdo = self::mysql([$commitFailure]);

        self::assertSame($commitFailure, self::thrownBy(static fn() => (new PdoTransactionRunner($pdo))->run(
            static fn(): string => 'never returned',
        )));
        self::assertSame([self::COMMIT, self::ROLLBACK], $pdo->executedStatements);
        self::assertSame(0, $pdo->commitCalls);
    }

    public function testUnacknowledgedCommitIsNeverReportedAsCommitted(): void
    {
        $pdo = self::mysql([false]);

        $thrown = self::thrownBy(static fn() => (new PdoTransactionRunner($pdo))->run(
            static fn(): string => 'never returned',
        ));

        self::assertInstanceOf(TransactionExecutionException::class, $thrown);
        self::assertSame([self::COMMIT, self::ROLLBACK], $pdo->executedStatements);
    }

    public function testCallbackThatEndedTheTransactionKeepsThePdoCommitFailure(): void
    {
        $pdo = self::mysql();

        $thrown = self::thrownBy(static fn() => (new PdoTransactionRunner($pdo))->run(
            static function () use ($pdo): string {
                $pdo->commit();

                return 'manually committed';
            },
        ));

        self::assertInstanceOf(PDOException::class, $thrown);
        self::assertSame('There is no active transaction', $thrown->getMessage());
        self::assertSame(2, $pdo->commitCalls);
        self::assertSame([], $pdo->executedStatements);
    }

    public function testDeadlockReplayStillProbesAndEndsTheFinalAttemptExplicitly(): void
    {
        $pdo = self::mysql();
        $calls = 0;

        $result = (new PdoTransactionRunner($pdo, 1))->run(static function () use ($pdo, &$calls): string {
            if (++$calls === 1) {
                $pdo->endTransactionOnServer();

                throw PdoErrors::deadlock();
            }

            return 'replayed';
        });

        self::assertSame('replayed', $result);
        self::assertSame(['DO 0', self::COMMIT], $pdo->executedStatements);
        self::assertSame(2, $pdo->beginTransactionCalls);
    }

    public function testFalseResultRequiresAnAcknowledgedExplicitRollbackToIdle(): void
    {
        $pdo = self::mysql();

        self::assertFalse((new OwnedTransactionExecutor($pdo, 0))->run(self::incompleteOperation(...), true));
        self::assertSame([self::ROLLBACK], $pdo->executedStatements);
        self::assertSame(0, $pdo->rollBackCalls);

        $unacknowledged = self::mysql([false]);
        $thrown = self::thrownBy(static fn() => (new OwnedTransactionExecutor($unacknowledged, 0))->run(
            self::incompleteOperation(...),
            true,
        ));

        self::assertInstanceOf(TransactionExecutionException::class, $thrown);
        self::assertSame([self::ROLLBACK], $unacknowledged->executedStatements);
    }

    public function testOtherDriversKeepThePdoTransactionMethods(): void
    {
        $pdo = new RetryTransactionPdo();

        self::assertSame('result', (new PdoTransactionRunner($pdo))->run(static fn(): string => 'result'));
        self::assertSame(1, $pdo->commitCalls);
        self::assertSame([], $pdo->executedStatements);
    }

    /** An operation that reports an ordinary unsuccessful result, as raw Ordering does. */
    private static function incompleteOperation(): bool
    {
        return false;
    }

    /** @param list<int|false|Throwable> $execResults */
    private static function mysql(array $execResults = []): RetryTransactionPdo
    {
        $pdo = new RetryTransactionPdo(execResults: $execResults);
        $pdo->driverName = 'mysql';

        return $pdo;
    }

    private static function thrownBy(callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $throwable) {
            return $throwable;
        }

        self::fail('Expected a Throwable.');
    }
}
