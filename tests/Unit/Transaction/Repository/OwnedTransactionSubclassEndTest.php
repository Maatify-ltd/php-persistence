<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Maatify\PhpPersistence\Tests\Support\Transaction\RetryTransactionPdo;
use Maatify\PhpPersistence\Transaction\Repository\OwnedTransactionExecutor;
use Maatify\PhpPersistence\Transaction\Repository\PdoSavepointTransactionRunner;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * A PDO subclass keeps its commit() and rollBack() overrides under DEC-039.
 * The double does not support getAttribute(), so these cases also prove that
 * the native-class check runs before the driver name is read. The explicit
 * pdo_mysql end is covered by the Integration suite on native connections.
 */
final class OwnedTransactionSubclassEndTest extends TestCase
{
    public function testBothRunnersCommitThroughTheSubclassOverride(): void
    {
        foreach ([PdoTransactionRunner::class, PdoSavepointTransactionRunner::class] as $runner) {
            $pdo = new RetryTransactionPdo();

            self::assertSame('result', (new $runner($pdo))->run(static fn(): string => 'result'));
            self::assertSame(1, $pdo->commitCalls);
            self::assertSame(0, $pdo->rollBackCalls);
            self::assertSame([], $pdo->executedStatements);
        }
    }

    public function testCallbackFailureRollsBackThroughTheSubclassOverride(): void
    {
        $pdo = new RetryTransactionPdo();
        $failure = new RuntimeException('callback');

        $thrown = null;
        try {
            (new PdoTransactionRunner($pdo))->run(static fn(): never => throw $failure);
        } catch (Throwable $caught) {
            $thrown = $caught;
        }

        self::assertSame($failure, $thrown);
        self::assertSame(0, $pdo->commitCalls);
        self::assertSame(1, $pdo->rollBackCalls);
        self::assertSame([], $pdo->executedStatements);
    }

    public function testFalseResultRollsBackThroughTheSubclassOverride(): void
    {
        $pdo = new RetryTransactionPdo();

        self::assertFalse((new OwnedTransactionExecutor($pdo, 0))->run(self::incompleteOperation(...), true));
        self::assertSame(1, $pdo->rollBackCalls);
        self::assertSame([], $pdo->executedStatements);
        self::assertFalse($pdo->inTransaction());
    }

    /** An operation that reports an ordinary unsuccessful result, as raw Ordering does. */
    private static function incompleteOperation(): bool
    {
        return false;
    }
}
