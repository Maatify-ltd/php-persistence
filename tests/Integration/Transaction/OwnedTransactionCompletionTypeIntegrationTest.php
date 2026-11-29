<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Transaction\Repository\PdoSavepointTransactionRunner;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;
use PDO;
use PDOException;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

/**
 * A package-owned transaction on a native pdo_mysql connection ends without a
 * chained transaction or session release under every session completion_type
 * (DEC-039). The session setting stays under Host control, and a PDO subclass
 * keeps its commit() override.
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

        try {
            $result = (new $runner($pdo))->run(static fn(): int|false => $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)"));

            self::assertSame(1, $result);
            $this->assertIdleSameSession($pdo, $session, $completionType);
            self::assertSame([10], $this->values($observer, $table));

            // A second owned call must own and commit its own transaction instead of joining a chained one.
            (new $runner($pdo))->run(static fn(): int|false => $pdo->exec("INSERT INTO `$table` (id, v) VALUES (2, 20)"));

            $this->assertIdleSameSession($pdo, $session, $completionType);
            self::assertSame([10, 20], $this->values($observer, $table));
        } finally {
            self::restoreSession($pdo);
        }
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

        try {
            self::assertSame($failure, $thrown);
            $this->assertIdleSameSession($pdo, $session, $completionType);
            self::assertSame([], $this->values($observer, $table));
        } finally {
            self::restoreSession($pdo);
        }
    }

    public function testCallbackChangeOfCompletionTypeDoesNotChainTheOwnedEnd(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $session = $this->prepareSession($pdo, 0);

        try {
            (new PdoTransactionRunner($pdo))->run(static function () use ($pdo, $table): void {
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
                $pdo->exec('SET SESSION completion_type = 1');
            });

            $this->assertIdleSameSession($pdo, $session, 1);
            self::assertSame([10], $this->values($observer, $table));
        } finally {
            self::restoreSession($pdo);
        }
    }

    public function testPdoMysqlInstanceEndsWithoutChain(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = PDO::connect($this->dsn(), self::setting('USER'), self::setting('PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame(Mysql::class, $pdo::class);
        $session = $this->prepareSession($pdo, 1);

        try {
            (new PdoTransactionRunner($pdo))->run(static fn(): int|false => $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)"));

            $this->assertIdleSameSession($pdo, $session, 1);
            self::assertSame([10], $this->values($observer, $table));
        } finally {
            self::restoreSession($pdo);
        }
    }

    public function testPdoSubclassKeepsItsCommitOverrideAndTheSessionEffect(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = new class ($this->dsn(), self::setting('USER'), self::setting('PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) extends PDO {
            public int $commits = 0;

            public function commit(): bool
            {
                ++$this->commits;

                return parent::commit();
            }
        };
        $pdo->exec('SET SESSION completion_type = 1');

        try {
            (new PdoTransactionRunner($pdo))->run(static fn(): int|false => $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)"));

            self::assertSame(1, $pdo->commits);
            self::assertSame([10], $this->values($observer, $table));
            self::assertTrue($pdo->inTransaction(), 'A subclass keeps the 1.0.0 PDO::commit() session effect.');
        } finally {
            self::restoreSession($pdo);
        }
    }

    public function testCallbackThatEndedTheTransactionKeepsThePdoCommitFailure(): void
    {
        $observer = $this->connect();
        $table = $this->createTable($observer);
        $pdo = $this->connect();
        $session = $this->prepareSession($pdo, 1);
        $thrown = null;

        try {
            (new PdoTransactionRunner($pdo))->run(static function () use ($pdo, $table): string {
                $pdo->exec("INSERT INTO `$table` (id, v) VALUES (1, 10)");
                $pdo->exec('COMMIT AND NO CHAIN NO RELEASE');

                return 'ended by the callback';
            });
        } catch (PDOException $caught) {
            $thrown = $caught;
        }

        try {
            self::assertInstanceOf(PDOException::class, $thrown);
            self::assertSame('There is no active transaction', $thrown->getMessage());
            $this->assertIdleSameSession($pdo, $session, 1);
            self::assertSame([10], $this->values($observer, $table));
        } finally {
            self::restoreSession($pdo);
        }
    }

    private function dsn(): string
    {
        return 'mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE');
    }

    private function prepareSession(PDO $pdo, int $completionType): string
    {
        $pdo->exec('SET SESSION completion_type = ' . $completionType);

        return $this->scalar($pdo, 'SELECT CONNECTION_ID()');
    }

    /**
     * Ends any leftover transaction without chaining or release and restores the
     * default completion_type, so a failed assertion cannot cascade into tearDown.
     */
    private static function restoreSession(PDO $pdo): void
    {
        try {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK AND NO CHAIN NO RELEASE');
            }
            $pdo->exec('SET SESSION completion_type = 0');
        } catch (PDOException) {
            // A released session has nothing left to restore.
        }
    }

    private function assertIdleSameSession(PDO $pdo, string $session, int $completionType): void
    {
        self::assertFalse($pdo->inTransaction(), 'The owned transaction must not chain into a new one.');
        self::assertSame($session, $this->scalar($pdo, 'SELECT CONNECTION_ID()'), 'The owned end must not release the session.');
        self::assertFalse($pdo->inTransaction(), 'The server reports no transaction after a successful statement.');
        self::assertSame(['NO_CHAIN', 'CHAIN', 'RELEASE'][$completionType], $this->scalar($pdo, 'SELECT @@session.completion_type'));
    }
}
