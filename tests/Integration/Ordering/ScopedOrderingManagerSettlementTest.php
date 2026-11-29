<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Ordering;

use Maatify\PhpPersistence\Ordering\Config\ScopedOrderingConfig;
use Maatify\PhpPersistence\Ordering\Repository\ScopedOrderingManager;
use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Tests\Integration\Support\FaultInjectingPdo;
use Maatify\PhpPersistence\Tests\Integration\Support\ObservedOrderingUpdateStatement;
use Maatify\PhpPersistence\Tests\Integration\Support\PartnerProcess;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use PDOException;
use PDOStatement;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;

final class ScopedOrderingManagerSettlementTest extends IntegrationTestCase
{
    /** @return iterable<string, array{bool, ?string, bool}> */
    public static function settlementOutcomes(): iterable
    {
        yield 'owned rollback acknowledged' => [false, null, false];
        yield 'Host undo and release acknowledged' => [true, null, false];
        foreach (['ROLLBACK', 'ROLLBACK TO SAVEPOINT', 'RELEASE SAVEPOINT'] as $control) {
            $hostOwns = $control !== 'ROLLBACK';
            yield "$control returns false" => [$hostOwns, $control, false];
            yield "$control throws" => [$hostOwns, $control, true];
        }
    }

    #[DataProvider('settlementOutcomes')]
    public function testRawZeroRowMoveRequiresConfirmedSettlement(bool $hostOwns, ?string $control, bool $throws): void
    {
        $observer = $this->connect();
        $table = 'it_' . bin2hex(random_bytes(6)) . '_order_settlement';
        $observer->exec("CREATE TABLE `$table` (id INT PRIMARY KEY, scope_id INT NOT NULL, position INT NOT NULL, marker INT NOT NULL DEFAULT 0, INDEX (scope_id, position)) ENGINE=InnoDB");
        $writer = null;

        try {
            $observer->exec("INSERT INTO `$table` (id, scope_id, position) VALUES (1, 10, 1), (2, 10, 2), (3, 10, 3), (4, 20, 1)");
            $this->keepTargetPosition($table);

            $writer = $this->faultConnection();
            $affectedRows = [];
            $observeUpdate = static function (int $count) use (&$affectedRows): void {
                $affectedRows[] = $count;
            };
            self::assertTrue($writer->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ObservedOrderingUpdateStatement::class, [$observeUpdate]]));
            if ($hostOwns) {
                self::assertTrue($writer->beginTransaction());
                self::assertSame(1, $writer->exec("UPDATE `$table` SET marker = 1 WHERE id = 4"));
            }

            $injected = $throws ? new PDOException('Injected Ordering settlement failure.') : null;
            if ($control === 'ROLLBACK') {
                $writer->failNextRollback($injected ?? false);
            } elseif ($control !== null) {
                $writer->failExec('/\A' . $control . ' /', $injected ?? 'false');
            }

            $result = null;
            $failure = null;
            $config = new ScopedOrderingConfig(
                table: $table,
                orderColumn: 'position',
                scopeColumn: 'scope_id',
                deletedAtColumn: null,
            );
            try {
                $result = (new ScopedOrderingManager())->moveWithinScope($writer, $config, 10, 3, 1);
            } catch (PDOException|TransactionExecutionException $exception) {
                $failure = $exception;
            }

            self::assertSame([2, 0], $affectedRows, 'The real range shift changes two rows and the target UPDATE changes zero.');
            $active = $hostOwns || $control === 'ROLLBACK';
            $shiftsPending = $control === 'ROLLBACK' || $control === 'ROLLBACK TO SAVEPOINT';
            self::assertSame($active, $writer->inTransaction());
            self::assertSame($shiftsPending ? [2, 3, 3, 1] : [1, 2, 3, 1], $this->positions($writer, $table));
            self::assertSame([1, 2, 3, 1], $this->positions($observer, $table));
            self::assertSame($hostOwns ? '1' : '0', $this->scalar($writer, "SELECT marker FROM `$table` WHERE id = 4"));
            self::assertSame('0', $this->scalar($observer, "SELECT marker FROM `$table` WHERE id = 4"));

            if ($hostOwns) {
                $this->assertLocalControlSequence($writer->savepointStatements(), $control === 'ROLLBACK TO SAVEPOINT');
            } else {
                self::assertSame([], $writer->savepointStatements());
            }

            if ($control === null) {
                self::assertNull($failure);
                self::assertFalse($result);
            } else {
                self::assertNull($result, 'Failed settlement cannot return the ordinary false result.');
                if ($injected !== null) {
                    self::assertSame($injected, $failure);
                } else {
                    self::assertInstanceOf(TransactionExecutionException::class, $failure);
                }
            }

            $hostCommitsMarker = $hostOwns && !$shiftsPending;
            if ($hostCommitsMarker) {
                self::assertTrue($writer->commit());
            } elseif ($active) {
                self::assertTrue($writer->rollBack());
            }

            self::assertFalse($writer->inTransaction());
            self::assertSame([1, 2, 3, 1], $this->positions($observer, $table));
            self::assertSame($hostCommitsMarker ? '1' : '0', $this->scalar($observer, "SELECT marker FROM `$table` WHERE id = 4"));
        } finally {
            try {
                if ($writer?->inTransaction()) {
                    $writer->exec('ROLLBACK');
                }
            } finally {
                $writer = null;
                $observer->exec("DROP TABLE IF EXISTS `$table`");
            }
        }
    }

    /** @return iterable<string, array{int, string}> */
    public static function completionTypes(): iterable
    {
        yield 'NO_CHAIN' => [0, 'NO_CHAIN'];
        yield 'CHAIN' => [1, 'CHAIN'];
        yield 'RELEASE' => [2, 'RELEASE'];
    }

    /** DEC-039 and DEC-034: the native owned rollback after a real range shift. */
    #[DataProvider('completionTypes')]
    public function testNativeOwnedZeroRowMoveRollsBackRealShiftsUnderCompletionType(int $completionType, string $name): void
    {
        $observer = $this->connect();
        $table = $this->createSettlementTable($observer);
        $writer = null;

        try {
            $writer = new PDO(self::dsn(), self::setting('USER'), self::setting('PASSWORD'), self::writerOptions(PDO::ERRMODE_EXCEPTION, 10));
            self::assertSame(PDO::class, $writer::class, 'The explicit end applies only to an exact native class.');
            $affectedRows = [];
            $observeUpdate = static function (int $count) use (&$affectedRows): void {
                $affectedRows[] = $count;
            };
            self::assertTrue($writer->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ObservedOrderingUpdateStatement::class, [$observeUpdate]]));
            $writer->exec('SET SESSION completion_type = ' . $completionType);
            $session = $this->scalar($writer, 'SELECT CONNECTION_ID()');

            $result = null;
            $failure = null;
            try {
                $result = (new ScopedOrderingManager())->moveWithinScope($writer, self::settlementConfig($table), 10, 3, 1);
            } catch (PDOException|TransactionExecutionException $exception) {
                $failure = $exception;
            }

            self::assertSame([2, 0], $affectedRows, 'The real range shift changes two rows and the target UPDATE changes zero.');
            self::assertNull($failure, 'The acknowledged explicit rollback settles the move.');
            self::assertFalse($result);
            self::assertFalse($writer->inTransaction(), 'The owned rollback must not chain into a new transaction.');
            self::assertSame($session, $this->scalar($writer, 'SELECT CONNECTION_ID()'), 'The owned rollback must not release the session.');
            self::assertFalse($writer->inTransaction(), 'The server reports no transaction after a successful statement.');
            self::assertSame($name, $this->scalar($writer, 'SELECT @@session.completion_type'));
            self::assertSame([1, 2, 3, 1], $this->positions($writer, $table));
            self::assertSame([1, 2, 3, 1], $this->positions($observer, $table));
        } finally {
            self::endLeftoverWork($writer);
            $writer = null;
            $observer->exec("DROP TABLE IF EXISTS `$table`");
        }
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function lostRollbackReplies(): iterable
    {
        foreach (['before' => 'COMMAND NOT FORWARDED', 'after' => 'SERVER OK WITHHELD'] as $stage => $evidence) {
            yield "$stage, exception mode" => [$stage, $evidence, PDO::ERRMODE_EXCEPTION];
            yield "$stage, silent mode" => [$stage, $evidence, PDO::ERRMODE_SILENT];
        }
    }

    /** DEC-039 and DEC-034: an unconfirmed native rollback never yields the ordinary false. */
    #[DataProvider('lostRollbackReplies')]
    public function testLostNativeOwnedRollbackReplyNeverReturnsFalse(string $stage, string $evidence, int $errorMode): void
    {
        $observer = $this->connect();
        $table = $this->createSettlementTable($observer);
        $relay = PartnerProcess::start([PHP_BINARY, dirname(__DIR__) . '/Support/SnapshotEndResponseProxy.php', 'ROLLBACK AND NO CHAIN NO RELEASE', $stage]);
        $writer = null;

        try {
            $ready = $relay->readLine(12.0);
            if (preg_match('/\AREADY 127\.0\.0\.1:([0-9]+)\z/', $ready, $endpoint) !== 1) {
                self::fail('The transaction control relay did not start.');
            }
            $dsn = 'mysql:host=127.0.0.1;port=' . $endpoint[1] . ';dbname=' . self::setting('DATABASE');
            $writer = new PDO($dsn, self::setting('USER'), self::setting('PASSWORD'), self::writerOptions($errorMode, 8));
            $affectedRows = [];
            $observeUpdate = static function (int $count) use (&$affectedRows): void {
                $affectedRows[] = $count;
            };
            self::assertTrue($writer->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ObservedOrderingUpdateStatement::class, [$observeUpdate]]));

            $result = null;
            $failure = null;
            try {
                $result = (new ScopedOrderingManager())->moveWithinScope($writer, self::settlementConfig($table), 10, 3, 1);
            } catch (PDOException|TransactionExecutionException $exception) {
                $failure = $exception;
            }

            self::assertSame([2, 0], $affectedRows, 'The real range shift changes two rows and the target UPDATE changes zero.');
            self::assertNull($result, 'An unconfirmed rollback cannot return the ordinary false result.');
            if ($errorMode === PDO::ERRMODE_SILENT) {
                self::assertInstanceOf(TransactionExecutionException::class, $failure);
            } else {
                self::assertInstanceOf(PDOException::class, $failure, 'The driver failure propagates unchanged.');
                self::assertContains(self::driverCode($failure), [2006, 2013]);
            }
            self::assertSame($evidence, $relay->readLine(12.0));
            $writer = null;
            self::assertSame([1, 2, 3, 1], $this->positions($observer, $table), 'No partial write is visible after the session is gone.');
        } finally {
            $relay->stop();
            $writer = null;
            $observer->exec("DROP TABLE IF EXISTS `$table`");
        }
    }

    /** @return non-empty-string */
    private function createSettlementTable(PDO $observer): string
    {
        $table = 'it_' . bin2hex(random_bytes(6)) . '_order_settlement';
        $observer->exec("CREATE TABLE `$table` (id INT PRIMARY KEY, scope_id INT NOT NULL, position INT NOT NULL, marker INT NOT NULL DEFAULT 0, INDEX (scope_id, position)) ENGINE=InnoDB");
        try {
            $observer->exec("INSERT INTO `$table` (id, scope_id, position) VALUES (1, 10, 1), (2, 10, 2), (3, 10, 3), (4, 20, 1)");
            $this->keepTargetPosition($table);
        } catch (PDOException $failure) {
            $observer->exec("DROP TABLE IF EXISTS `$table`");

            throw $failure;
        }

        return $table;
    }

    /** @param non-empty-string $table */
    private static function settlementConfig(string $table): ScopedOrderingConfig
    {
        return new ScopedOrderingConfig(
            table: $table,
            orderColumn: 'position',
            scopeColumn: 'scope_id',
            deletedAtColumn: null,
        );
    }

    /** @return array<int, mixed> */
    private static function writerOptions(int $errorMode, int $timeout): array
    {
        return [
            PDO::ATTR_ERRMODE => $errorMode,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => $timeout,
            Mysql::ATTR_FOUND_ROWS => false,
        ];
    }

    /**
     * Ends any leftover transaction without chaining or release and restores the
     * default completion_type, so cleanup cannot replace the original failure.
     */
    private static function endLeftoverWork(?PDO $writer): void
    {
        if ($writer === null) {
            return;
        }
        try {
            if ($writer->inTransaction()) {
                $writer->exec('ROLLBACK AND NO CHAIN NO RELEASE');
            }
            $writer->exec('SET SESSION completion_type = 0');
        } catch (PDOException) {
            // A released or broken session holds no transaction to clean up.
        }
    }

    private function keepTargetPosition(string $table): void
    {
        // Only fixture DDL uses the privileged account. The move uses the test application account.
        $admin = new PDO(self::dsn(), 'root', self::setting('ADMIN_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
        $admin->exec("CREATE TRIGGER `{$table}_target` BEFORE UPDATE ON `$table` FOR EACH ROW SET NEW.position = IF(OLD.id = 3, OLD.position, NEW.position)");
    }

    private function faultConnection(): FaultInjectingPdo
    {
        return new FaultInjectingPdo(self::dsn(), self::setting('USER'), self::setting('PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 10,
            Mysql::ATTR_FOUND_ROWS => false,
        ]);
    }

    private static function dsn(): string
    {
        return 'mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE');
    }

    /** @return list<int> */
    private function positions(PDO $pdo, string $table): array
    {
        $statement = $pdo->query("SELECT position FROM `$table` ORDER BY id");
        self::assertInstanceOf(PDOStatement::class, $statement);

        $positions = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $position) {
            self::assertIsNumeric($position);
            $positions[] = (int) $position;
        }

        return $positions;
    }

    /** @param list<string> $statements */
    private function assertLocalControlSequence(array $statements, bool $undoFailed): void
    {
        self::assertCount($undoFailed ? 2 : 3, $statements);
        $savepoint = $statements[0];
        self::assertMatchesRegularExpression('/\ASAVEPOINT maatify_persistence_sp_[0-9a-f]{32}\z/', $savepoint);
        self::assertSame('ROLLBACK TO ' . $savepoint, $statements[1]);
        if (!$undoFailed) {
            self::assertSame('RELEASE ' . $savepoint, $statements[2]);
        }
    }
}
