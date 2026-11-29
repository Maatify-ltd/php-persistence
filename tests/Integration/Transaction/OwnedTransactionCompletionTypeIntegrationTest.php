<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Transaction\Repository\PdoSavepointTransactionRunner;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

/**
 * A package-owned transaction ends without a chained transaction or session
 * release under every session completion_type (DEC-039). The session setting
 * stays under Host control.
 */
final class OwnedTransactionCompletionTypeIntegrationTest extends IntegrationTestCase
{
    /** @return iterable<string, array{class-string<PdoTransactionRunner|PdoSavepointTransactionRunner>, int}> */
    public static function runnersAndCompletionTypes(): iterable
    {
        foreach ([PdoTransactionRunner::class, PdoSavepointTransactionRunner::class] as $runner) {
            foreach ([0 => 'NO_CHAIN', 1 => 'CHAIN', 2 => 'RELEASE'] as $type => $name) {
                yield substr(strrchr($runner, '\\') ?: $runner, 1) . ' ' . $name => [$runner, $type];
            }
        }
    }

    /** @param class-string<PdoTransactionRunner|PdoSavepointTransactionRunner> $runner */
    #[DataProvider('runnersAndCompletionTypes')]
    public function testCommittedWorkLeavesTheSameSessionIdleAndOwnable(string $runner, int $completionType): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $session = $this->prepareSession($pdo, $completionType);

        $result = (new $runner($pdo))->run(static fn(): int|false => $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)"));

        self::assertSame(1, $result);
        $this->assertIdleSameSession($pdo, $session, $completionType);
        self::assertSame([10], $this->values($observer, $table));

        // A second owned call must own and commit its own transaction instead of joining a chained one.
        (new $runner($pdo))->run(static fn(): int|false => $pdo->exec("INSERT INTO `$table` (id, v) VALUES (2, 20)"));

        $this->assertIdleSameSession($pdo, $session, $completionType);
        self::assertSame([10, 20], $this->values($observer, $table));
        $pdo->exec('SET SESSION completion_type = 0');
    }

    /** @param class-string<PdoTransactionRunner|PdoSavepointTransactionRunner> $runner */
    #[DataProvider('runnersAndCompletionTypes')]
    public function testFailedWorkRollsBackAndKeepsTheOriginalThrowable(string $runner, int $completionType): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $session = $this->prepareSession($pdo, $completionType);
        $failure = new RuntimeException('Operation rejected.');

        $thrown = null;
        try {
            (new $runner($pdo))->run(static function () use ($pdo, $table, $failure): never {
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");

                throw $failure;
            });
        } catch (Throwable $caught) {
            $thrown = $caught;
        }

        self::assertSame($failure, $thrown);
        $this->assertIdleSameSession($pdo, $session, $completionType);
        self::assertSame([], $this->values($observer, $table));
        $pdo->exec('SET SESSION completion_type = 0');
    }

    public function testCallbackChangeOfCompletionTypeDoesNotChainTheOwnedEnd(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $session = $this->prepareSession($pdo, 0);

        (new PdoTransactionRunner($pdo))->run(static function () use ($pdo, $table): void {
            $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
            $pdo->exec('SET SESSION completion_type = 1');
        });

        $this->assertIdleSameSession($pdo, $session, 1);
        self::assertSame([10], $this->values($observer, $table));
        $pdo->exec('SET SESSION completion_type = 0');
    }

    private function prepareSession(PDO $pdo, int $completionType): string
    {
        $pdo->exec('SET SESSION completion_type = ' . $completionType);

        return $this->scalar($pdo, 'SELECT CONNECTION_ID()');
    }

    private function assertIdleSameSession(PDO $pdo, string $session, int $completionType): void
    {
        self::assertFalse($pdo->inTransaction(), 'The owned transaction must not chain into a new one.');
        self::assertSame($session, $this->scalar($pdo, 'SELECT CONNECTION_ID()'), 'The owned end must not release the session.');
        self::assertFalse($pdo->inTransaction(), 'The server reports no transaction after a successful statement.');
        self::assertSame(['NO_CHAIN', 'CHAIN', 'RELEASE'][$completionType], $this->scalar($pdo, 'SELECT @@session.completion_type'));
    }
}
