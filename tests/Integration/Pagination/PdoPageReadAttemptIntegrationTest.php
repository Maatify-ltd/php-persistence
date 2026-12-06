<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Pagination;

use Fiber;
use LogicException;
use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\Enum\PageReadFailureStageEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadPolicyEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadScopeEnum;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;
use Maatify\PhpPersistence\Pagination\Exception\InvalidPaginationQueryException;
use Maatify\PhpPersistence\Pagination\Repository\PageReadAttemptExecution;
use Maatify\PhpPersistence\Pagination\Repository\PageReadEvidence;
use Maatify\PhpPersistence\Pagination\Repository\PaginationConnection;
use Maatify\PhpPersistence\Pagination\Repository\PaginationStatement;
use Maatify\PhpPersistence\Pagination\Repository\PdoPageReadAttempt;
use Maatify\PhpPersistence\Pagination\Repository\PdoPaginator;
use Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException;
use Maatify\PhpPersistence\Pagination\Repository\SnapshotReadResources;
use Maatify\PhpPersistence\Tests\Integration\Support\PartnerProcess;
use Maatify\PhpPersistence\Tests\Support\Pagination\PageReadFalseCloseStatement;
use Maatify\PhpPersistence\Tests\Support\Pagination\PageReadSelectiveCloseStatement;
use Maatify\PhpPersistence\Tests\Support\Pagination\PageReadThrowingCloseStatement;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameterValue;
use Throwable;

/**
 * Real-database evidence for the WU-R page read attempt (R4 of #121).
 * The deterministic concurrent write runs in the test relay between page
 * statements, so the reader stays an exact native PDO.
 */
final class PdoPageReadAttemptIntegrationTest extends PaginationIntegrationTestCase
{
    private const SUCCESS_OWNED = [
        'scope' => 'OWNED',
        'consistency' => 'SINGLE_SNAPSHOT',
        'transactionOutcome' => 'COMMITTED',
        'connectionObservation' => 'IDLE_OBSERVED',
        'hostAction' => 'NONE',
        'failureStage' => null,
        'cleanupStatus' => 'NOT_NEEDED',
        'failureSqlState' => null,
        'failureDriverCode' => null,
        'cleanupFailureStage' => null,
        'cleanupSqlState' => null,
        'cleanupDriverCode' => null,
    ];

    /** @var list<PartnerProcess> */
    private array $relays = [];

    /** @var list<string> */
    private array $streamingTables = [];

    protected function tearDown(): void
    {
        foreach ($this->relays as $relay) {
            $relay->stop();
        }
        $this->relays = [];
        foreach ($this->streamingTables as $table) {
            $this->rootConnection()->exec("DROP TABLE IF EXISTS `$table`");
        }
        $this->streamingTables = [];
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function snapshotCases(): iterable
    {
        $completion = 0;
        foreach (['REPEATABLE READ', 'READ COMMITTED'] as $isolation) {
            foreach (['insert', 'update', 'delete'] as $operation) {
                yield "$isolation default, $operation, completion_type=$completion" => [$isolation, $operation, $completion];
                $completion = ($completion + 1) % 3;
            }
        }
    }

    /** Total, filtered and data come from one owned read view under either session default. */
    #[DataProvider('snapshotCases')]
    public function testOwnedReadIsOneSnapshotUnderEitherSessionDefault(string $isolation, string $operation, int $completionType): void
    {
        [$admin, $table] = $this->connectWithPaginationTable();
        $original = $this->insertMultiTenantDataset($admin, $table);
        $relay = $this->relay('UPDATE', 'page-read-barrier', $table, $operation);
        $reader = $this->relayed($relay);
        $reader->exec("SET SESSION TRANSACTION ISOLATION LEVEL $isolation");
        $reader->exec('SET SESSION completion_type = ' . $completionType);
        $session = $this->scalar($reader, 'SELECT CONNECTION_ID()');

        $attempt = new PdoPageReadAttempt();
        $page = $attempt->run($reader, $this->descriptor($table), new PageRequest(1, 10, 'id', 'ASC'), $this->config(), static fn(array $row): array => $row);

        self::assertSame('BARRIER WRITE COMMITTED', $relay->readLine(12.0));
        self::assertSame([4, 3], [$page->total, $page->filtered]);
        self::assertSame(array_slice($original, 0, 3), array_map(static fn(mixed $id): int => is_numeric($id) ? (int) $id : 0, array_column($page->data, 'id')));
        self::assertSame(self::SUCCESS_OWNED, $this->receipt($attempt));
        self::assertFalse($reader->inTransaction());
        self::assertSame($session, $this->scalar($reader, 'SELECT CONNECTION_ID()'), 'The explicit end must not release the session.');
        self::assertSame(['NO_CHAIN', 'CHAIN', 'RELEASE'][$completionType], $this->scalar($reader, 'SELECT @@SESSION.completion_type'));
        self::assertSame(str_replace(' ', '-', $isolation), $this->sessionIsolation($reader));
        $fresh = (new PdoPaginator())->paginate($reader, $this->descriptor($table), new PageRequest(1, 10, 'id', 'ASC'), $this->config(), static fn(array $row): array => $row);
        self::assertSame($operation === 'insert' ? 4 : 2, $fresh->filtered, 'The barrier write was committed and is visible afterwards.');
        $reader->exec('SET SESSION completion_type = 0');
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function driverModes(): iterable
    {
        foreach ([false, true] as $emulate) {
            foreach ([true, false] as $buffered) {
                yield 'emulate=' . ($emulate ? 'on' : 'off') . ', buffered=' . ($buffered ? 'on' : 'off') => [$emulate, $buffered];
            }
        }
    }

    #[DataProvider('driverModes')]
    public function testOwnedSnapshotHoldsInEveryPrepareAndBufferingMode(bool $emulate, bool $buffered): void
    {
        [$admin, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($admin, $table);
        $relay = $this->relay('UPDATE', 'page-read-barrier', $table, 'insert');
        $reader = $this->relayed($relay, [PDO::ATTR_EMULATE_PREPARES => $emulate, \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => $buffered]);
        $reader->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');

        $attempt = new PdoPageReadAttempt();
        $page = $attempt->run($reader, $this->descriptor($table), new PageRequest(1, 10, 'id', 'ASC'), $this->config(), static fn(array $row): array => $row);

        self::assertSame('BARRIER WRITE COMMITTED', $relay->readLine(12.0));
        self::assertSame([4, 3, 3], [$page->total, $page->filtered, count($page->data)]);
        self::assertSame(self::SUCCESS_OWNED, $this->receipt($attempt));
        self::assertFalse($reader->inTransaction());
    }

    /**
     * The opt-in policy reads in the Host transaction without any transaction control.
     *
     * @param list<int> $expectedCounts
     */
    #[DataProvider('hostScopes')]
    public function testHostManagedReadFollowsTheHostScopeWithoutControl(string $scope, array $expectedCounts): void
    {
        [$admin, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($admin, $table);
        $relay = $this->relay('UPDATE', 'page-read-barrier', $table, 'insert');
        $reader = $this->relayed($relay);
        match ($scope) {
            'Host READ COMMITTED' => $reader->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED'),
            default => $reader->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ'),
        };
        if ($scope === 'autocommit=0') {
            $reader->exec('SET SESSION autocommit = 0');
        } else {
            self::assertTrue($reader->beginTransaction());
        }

        try {
            $attempt = new PdoPageReadAttempt(PageReadPolicyEnum::SnapshotOrHostTransaction);
            $page = $attempt->run($reader, $this->descriptor($table), new PageRequest(1, 10, 'id', 'ASC'), $this->config(), static fn(array $row): array => $row);

            self::assertSame('BARRIER WRITE COMMITTED', $relay->readLine(12.0));
            self::assertSame($expectedCounts, [$page->total, $page->filtered, count($page->data)]);
            self::assertSame([
                'scope' => 'HOST_MANAGED',
                'consistency' => 'HOST_DEFINED',
                'transactionOutcome' => 'NOT_OWNED',
                'connectionObservation' => 'ACTIVE_OBSERVED',
            ] + array_slice(self::SUCCESS_OWNED, 4), $this->receipt($attempt));
            self::assertTrue($reader->inTransaction(), 'The Host transaction, or the implicit one the read began, is left to the Host.');
        } finally {
            $reader->exec('ROLLBACK');
            $reader->exec('SET SESSION autocommit = 1');
        }
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function hostScopes(): iterable
    {
        yield 'Host READ COMMITTED' => ['Host READ COMMITTED', [4, 4, 4]];
        yield 'Host REPEATABLE READ' => ['Host REPEATABLE READ', [4, 3, 3]];
        yield 'autocommit=0' => ['autocommit=0', [4, 3, 3]];
    }

    /** @return iterable<string, array{bool}> */
    public static function strictRefusals(): iterable
    {
        yield 'active Host transaction' => [true];
        yield 'server autocommit=0' => [false];
    }

    #[DataProvider('strictRefusals')]
    public function testStrictPolicyRefusesHostScopesBeforeAnyControl(bool $activeHost): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        if ($activeHost) {
            self::assertTrue($reader->beginTransaction());
            $reader->exec("UPDATE `$table` SET score = score + 1 WHERE tenant_id = 2");
        } else {
            $reader->exec('SET SESSION autocommit = 0');
        }

        try {
            $attempt = new PdoPageReadAttempt();
            $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));

            self::assertInstanceOf(InvalidPaginationQueryException::class, $failure);
            self::assertSame([
                'scope' => 'NOT_ADMITTED',
                'consistency' => 'NOT_ESTABLISHED',
                'transactionOutcome' => 'NOT_STARTED',
                'connectionObservation' => $activeHost ? 'ACTIVE_OBSERVED' : 'IDLE_OBSERVED',
                'hostAction' => 'NONE',
                'failureStage' => 'PREFLIGHT',
            ] + array_slice(self::SUCCESS_OWNED, 6), $this->receipt($attempt));
            self::assertSame($activeHost, $reader->inTransaction(), 'The preflight reads no table and starts nothing.');
            if ($activeHost) {
                self::assertSame('51', $this->scalar($reader, "SELECT score FROM `$table` WHERE tenant_id = 2"), 'The Host write stays pending.');
            }
        } finally {
            $reader->exec('ROLLBACK');
            $reader->exec('SET SESSION autocommit = 1');
        }
    }

    /** A pending next-transaction setting cannot be detected; the explicit SET overrides it and consumes it. */
    public function testPendingNextTransactionSettingIsOverriddenAndConsumed(): void
    {
        [$admin, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($admin, $table);
        $relay = $this->relay('UPDATE', 'page-read-barrier', $table, 'insert');
        $reader = $this->relayed($relay);
        $reader->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');

        $attempt = new PdoPageReadAttempt();
        $page = $attempt->run($reader, $this->descriptor($table), new PageRequest(1, 10, 'id', 'ASC'), $this->config(), static fn(array $row): array => $row);

        self::assertSame('BARRIER WRITE COMMITTED', $relay->readLine(12.0));
        self::assertSame([4, 3, 3], [$page->total, $page->filtered, count($page->data)], 'SET REPEATABLE READ overrides a pending READ COMMITTED.');
        self::assertSame(self::SUCCESS_OWNED, $this->receipt($attempt));
        self::assertTrue($reader->beginTransaction());
        $first = $this->scalar($reader, "SELECT COUNT(*) FROM `$table`");
        $admin->exec("INSERT INTO `$table` (tenant_id, category, name, score, is_active, nullable_code, created_at) VALUES (3, 'book', 'Late', 1, 1, NULL, '2026-02-01 00:00:00')");
        self::assertSame($first, $this->scalar($reader, "SELECT COUNT(*) FROM `$table`"), 'The Host pending READ COMMITTED was consumed: its next transaction uses the session default.');
        self::assertTrue($reader->rollBack());
    }

    /** @return iterable<string, array{string, string, string, string, string}> */
    public static function lostControlReplies(): iterable
    {
        $set = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';
        $start = 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY';
        $commit = 'COMMIT AND NO CHAIN NO RELEASE';
        // Cleanup is owed and unconfirmed whenever an owned scope may still be open.
        yield 'SET not forwarded' => [$set, 'before', 'SET_ISOLATION', 'NOT_STARTED', 'NOT_NEEDED'];
        yield 'SET executed, reply lost' => [$set, 'after', 'SET_ISOLATION', 'NOT_STARTED', 'NOT_NEEDED'];
        yield 'SET acknowledged, then START lost' => [$set, 'after-ack', 'START', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'START not forwarded' => [$start, 'before', 'START', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'START executed, reply lost' => [$start, 'after', 'START', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'START acknowledged, confirmation lost' => [$start, 'after-ack', 'CONFIRM_START', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'COMMIT not forwarded' => [$commit, 'before', 'COMMIT', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'COMMIT executed, reply lost' => [$commit, 'after', 'COMMIT', 'UNKNOWN', 'UNCONFIRMED'];
        yield 'COMMIT acknowledged, post-check lost' => [$commit, 'after-ack', 'CONFIRM_AFTER_END', 'COMMITTED', 'NOT_NEEDED'];
    }

    /** No page, no blind end and no retry after a lost control reply. Acknowledged evidence is kept. */
    #[DataProvider('lostControlReplies')]
    public function testLostControlReplyNeverReturnsAPage(string $target, string $stage, string $failureStage, string $outcome, string $cleanup): void
    {
        [$admin, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($admin, $table);
        $relay = $this->relay($target, $stage);
        $reader = $this->relayed($relay);
        $attempt = new PdoPageReadAttempt();

        $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));

        self::assertInstanceOf(PDOException::class, $failure, 'The driver failure escapes unchanged.');
        $code = $failure->errorInfo[1] ?? null;
        self::assertContains($code, [2006, 2013]);
        self::assertSame([
            'scope' => 'OWNED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => $outcome,
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => $failureStage,
            'cleanupStatus' => $cleanup,
            'failureSqlState' => 'HY000',
            'failureDriverCode' => $code,
        ] + array_slice(self::SUCCESS_OWNED, 9), $this->receipt($attempt));
        self::assertSame(
            ['before' => 'COMMAND NOT FORWARDED', 'after' => 'SERVER OK WITHHELD', 'after-ack' => 'SERVER OK FORWARDED'][$stage],
            $relay->readLine(12.0),
            'The relay acted exactly at the requested phase.',
        );
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function lostRollbackReplies(): iterable
    {
        yield 'ROLLBACK not forwarded' => ['before', 'ROLLBACK', 'UNKNOWN'];
        yield 'ROLLBACK executed, reply lost' => ['after', 'ROLLBACK', 'UNKNOWN'];
        yield 'ROLLBACK acknowledged, post-check lost' => ['after-ack', 'CONFIRM_AFTER_END', 'ROLLED_BACK'];
    }

    /** A mapper failure keeps its identity. A lost rollback stays unconfirmed. */
    #[DataProvider('lostRollbackReplies')]
    public function testMapperFailureWithLostRollbackReplyKeepsThePrimaryThrowable(string $stage, string $cleanupStage, string $outcome): void
    {
        [$admin, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($admin, $table);
        $relay = $this->relay('ROLLBACK AND NO CHAIN NO RELEASE', $stage);
        $reader = $this->relayed($relay);
        $attempt = new PdoPageReadAttempt();
        $primary = new RuntimeException('mapper rejected the row');

        $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): never => throw $primary));

        self::assertSame($primary, $failure);
        $receipt = $this->receipt($attempt);
        self::assertSame([
            'scope' => 'OWNED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => $outcome,
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => 'READ',
            'cleanupStatus' => 'UNCONFIRMED',
            'failureSqlState' => null,
            'failureDriverCode' => null,
            'cleanupFailureStage' => $cleanupStage,
            'cleanupSqlState' => 'HY000',
        ], array_slice($receipt, 0, 11));
        self::assertContains($receipt['cleanupDriverCode'], [2006, 2013]);
    }

    /** A real read fault: the server interrupts the streaming data query from inside the mapper. */
    public function testRealInterruptedReadRollsBackAfterConfirmedRelease(): void
    {
        [$query, $config, $request] = $this->streamingFixture();
        $reader = $this->nativeConnection([\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => false]);
        $session = $this->scalar($reader, 'SELECT CONNECTION_ID()');
        $root = $this->rootConnection();
        $attempt = new PdoPageReadAttempt();
        $rows = 0;

        $failure = $this->thrownBy(fn() => $attempt->run($reader, $query, $request, $config, static function (array $row) use ($root, $session, &$rows): array {
            if (++$rows === 1) {
                $root->exec("KILL QUERY $session");
            }

            return $row;
        }));

        self::assertInstanceOf(PDOException::class, $failure);
        self::assertSame(['70100', 1317], [$failure->errorInfo[0] ?? null, $failure->errorInfo[1] ?? null]);
        self::assertSame([
            'scope' => 'OWNED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => 'ROLLED_BACK',
            'connectionObservation' => 'IDLE_OBSERVED',
            'hostAction' => 'NONE',
            'failureStage' => 'READ',
            'cleanupStatus' => 'CONFIRMED',
            'failureSqlState' => '70100',
            'failureDriverCode' => 1317,
            'cleanupFailureStage' => null,
            'cleanupSqlState' => null,
            'cleanupDriverCode' => null,
        ], $this->receipt($attempt));
        self::assertFalse($reader->inTransaction());
    }

    /** A real connection loss: closeCursor() can still report success, so the session check blocks any end. */
    public function testRealConnectionLossDuringReadSendsNoEnd(): void
    {
        [$query, $config, $request] = $this->streamingFixture();
        $reader = $this->nativeConnection([\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => false]);
        $session = $this->scalar($reader, 'SELECT CONNECTION_ID()');
        $root = $this->rootConnection();
        $attempt = new PdoPageReadAttempt();
        $rows = 0;

        $failure = $this->thrownBy(fn() => $attempt->run($reader, $query, $request, $config, static function (array $row) use ($root, $session, &$rows): array {
            if (++$rows === 1) {
                $root->exec("KILL CONNECTION $session");
            }

            return $row;
        }));

        self::assertInstanceOf(PDOException::class, $failure);
        $receipt = $this->receipt($attempt);
        self::assertSame('UNKNOWN', $receipt['transactionOutcome']);
        self::assertSame('UNCONFIRMED', $receipt['connectionObservation']);
        self::assertSame('STOP_AND_RECONCILE_CONNECTION', $receipt['hostAction']);
        self::assertSame('READ', $receipt['failureStage']);
        self::assertSame('UNCONFIRMED', $receipt['cleanupStatus']);
        self::assertContains($receipt['cleanupFailureStage'], ['CURSOR_RELEASE', 'CONFIRM_BEFORE_END']);
    }

    /** @return iterable<string, array{class-string<PDOStatement>}> */
    public static function syntheticCloseFailures(): iterable
    {
        yield 'closeCursor returns false' => [PageReadFalseCloseStatement::class];
        yield 'closeCursor throws' => [PageReadThrowingCloseStatement::class];
    }

    /**
     * Synthetic seam on the real cleanup path: an unconfirmed cursor release
     * stops cleanup before any end, and the owned transaction stays open.
     *
     * @param class-string<PDOStatement> $statementClass
     */
    #[DataProvider('syntheticCloseFailures')]
    public function testUnconfirmedCursorReleaseSendsNoEnd(string $statementClass): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        $session = $this->scalar($reader, 'SELECT CONNECTION_ID()');
        $reader->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        $reader->setAttribute(PDO::ATTR_STATEMENT_CLASS, [$statementClass]);
        $cursor = $reader->query("SELECT id FROM `$table`");
        self::assertInstanceOf(PDOStatement::class, $cursor);
        $reader->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        $resources = new SnapshotReadResources(static fn(string $message): Throwable => new PaginationExecutionException($message));
        $resources->track(new PaginationStatement($cursor));
        try {
            $this->assertUnconfirmedReleaseSendsNoEnd($reader, $resources, $session, $table);
        } finally {
            $reader->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
            $reader->exec('ROLLBACK');
        }
    }

    private function assertUnconfirmedReleaseSendsNoEnd(PDO $reader, SnapshotReadResources $resources, string $session, string $table): void
    {
        $before = $this->scalar($reader, "SELECT COUNT(*) FROM `$table`");
        $this->rootConnection()->exec("INSERT INTO `$table` (tenant_id, category, name, score, is_active, nullable_code, created_at) VALUES (5, 'book', 'After', 1, 1, NULL, '2026-03-01 00:00:00')");
        $evidence = new PageReadEvidence();
        $evidence->scope(PageReadScopeEnum::Owned);
        $evidence->startSent();
        $evidence->enter(PageReadFailureStageEnum::Read);
        $evidence->failed(new RuntimeException('primary read failure'));

        (new ReflectionMethod(PageReadAttemptExecution::class, 'rollBackAfterReadFailure'))
            ->invoke(new PageReadAttemptExecution(static fn(): PageReadPolicyEnum => PageReadPolicyEnum::SnapshotRequired), new PaginationConnection($reader, true), $resources, $evidence, $session);
        $receipt = $evidence->settle()->jsonSerialize();

        self::assertSame('UNKNOWN', $receipt['transactionOutcome']);
        self::assertSame('UNCONFIRMED', $receipt['cleanupStatus']);
        self::assertSame('CURSOR_RELEASE', $receipt['cleanupFailureStage']);
        self::assertSame('STOP_AND_RECONCILE_CONNECTION', $receipt['hostAction']);
        self::assertTrue($reader->inTransaction(), 'No end statement was sent.');
        self::assertSame($before, $this->scalar($reader, "SELECT COUNT(*) FROM `$table`"), 'The owned snapshot is still open: a later commit stays invisible.');
    }

    /** Exceptions created in the mapper and by the driver keep their identity; library frames carry no driver. */
    public function testThrowableIdentityAndLibraryTraceFrames(): void
    {
        [$admin, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($admin, $table);
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $created = null;
            $reader = $this->nativeConnection();
            $mapper = static function () use (&$created): never {
                $created = new RuntimeException('created inside the mapper', 0, new LogicException('previous'));

                throw $created;
            };
            $failure = $this->thrownBy(fn() => (new PdoPageReadAttempt())->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), $mapper));
            self::assertSame($created, $failure);
            self::assertSame([], $this->driverFrames($failure));

            [$streamQuery, $streamConfig, $streamRequest] = $this->streamingFixture();
            $reader = $this->nativeConnection([\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => false]);
            $session = $this->scalar($reader, 'SELECT CONNECTION_ID()');
            $root = $this->rootConnection();
            $rows = 0;
            $driverFailure = $this->thrownBy(fn() => (new PdoPageReadAttempt())->run($reader, $streamQuery, $streamRequest, $streamConfig, static function (array $row) use ($root, $session, &$rows): array {
                if (++$rows === 1) {
                    $root->exec("KILL QUERY $session");
                }

                return $row;
            }));
            self::assertInstanceOf(PDOException::class, $driverFailure);
            self::assertSame([], $this->driverFrames($driverFailure));

            $subclass = new class ('mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE'), self::setting('USER'), self::setting('PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) extends PDO {};
            $refusal = $this->thrownBy(fn() => (new PdoPageReadAttempt())->run($subclass, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));
            self::assertInstanceOf(InvalidPaginationQueryException::class, $refusal);
            self::assertSame([], $this->driverFrames($refusal));

            $relay = $this->relay('COMMIT AND NO CHAIN NO RELEASE', 'before');
            $relayed = $this->relayed($relay);
            $lost = $this->thrownBy(fn() => (new PdoPageReadAttempt())->run($relayed, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));
            self::assertInstanceOf(PDOException::class, $lost);
            self::assertSame([], $this->driverFrames($lost));
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }
    }

    public function testOneShotLifecycleRejectsReentryRepeatCloneAndSerialization(): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        $attempt = new PdoPageReadAttempt();
        $reentry = null;
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            self::assertNull($attempt->settlement());
            $page = $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), function (array $row) use ($attempt, $reader, $table, &$reentry): array {
                if ($reentry === null) {
                    self::assertNull($attempt->settlement(), 'The receipt is null while the attempt runs.');
                    $reentry = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));
                }

                return $row;
            });
            $receipt = $attempt->settlement();
            $repeat = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }

        self::assertInstanceOf(LogicException::class, $reentry);
        self::assertSame([], $this->driverFrames($reentry), 'A reentrant refusal carries no driver in library frames.');
        self::assertSame(3, $page->filtered);
        self::assertSame(self::SUCCESS_OWNED, $this->receipt($attempt));
        self::assertInstanceOf(LogicException::class, $repeat);
        self::assertSame([], $this->driverFrames($repeat), 'A repeated call drops the driver before its refusal.');
        self::assertSame($receipt, $attempt->settlement(), 'A rejected call never overwrites the terminal receipt.');
        self::assertInstanceOf(LogicException::class, $this->thrownBy(static fn() => serialize($attempt)));
        self::assertInstanceOf(\Error::class, $this->thrownBy(static fn() => clone($attempt)));
        self::assertFalse($reader->inTransaction());
    }

    /** A destroyed suspended Fiber leaves a conservative receipt, never a success or an idle claim. */
    public function testDestroyedFiberLeavesAConservativeReceipt(): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        $attempt = new PdoPageReadAttempt();
        $fiber = new Fiber(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static function (array $row): array {
            Fiber::suspend('inside mapper');

            return $row;
        }));

        self::assertSame('inside mapper', $fiber->start());
        self::assertNull($attempt->settlement());
        unset($fiber);
        gc_collect_cycles();

        self::assertSame([
            'scope' => 'OWNED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => 'UNKNOWN',
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => 'READ',
            'cleanupStatus' => 'UNCONFIRMED',
        ] + array_slice(self::SUCCESS_OWNED, 7), $this->receipt($attempt));
        // The Host applies the required action.
        $reader->exec('ROLLBACK');
    }

    /** @return iterable<string, array{string}> */
    public static function liveHostScopes(): iterable
    {
        yield 'active Host transaction with a pending write' => ['active'];
        yield 'autocommit=0 with a pending write' => ['autocommit=0'];
    }

    /**
     * A Host-managed mapper failure on a live session: the cursor is released,
     * the same session is observed, and only then is RESOLVE_HOST_SCOPE given.
     * The ledger proves no transaction control; the Host's own control commands
     * in the same ledger are the negative control.
     */
    #[DataProvider('liveHostScopes')]
    public function testHostMapperFailureOnALiveSessionResolvesTheHostScope(string $scope): void
    {
        [$admin, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($admin, $table);
        $relay = $this->relay('UPDATE', 'ledger');
        $reader = $this->relayed($relay);
        if ($scope === 'active') {
            self::assertTrue($reader->beginTransaction());
        } else {
            $reader->exec('SET SESSION autocommit = 0');
        }
        $reader->exec("UPDATE `$table` SET score = score + 1 WHERE tenant_id = 2");
        // An unrelated earlier Host diagnostic on the same PDO must not leak into the receipt.
        self::assertInstanceOf(PDOException::class, $this->thrownBy(static fn() => $reader->query('SELECT missing_column FROM missing_table_for_diagnostic')));
        $reader->query("SELECT 'attempt-begin'");
        $primary = new RuntimeException('mapper rejected the row');
        $attempt = new PdoPageReadAttempt(PageReadPolicyEnum::SnapshotOrHostTransaction);

        try {
            $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): never => throw $primary));
            $reader->query("SELECT 'attempt-end'");

            self::assertSame($primary, $failure);
            self::assertSame([
                'scope' => 'HOST_MANAGED',
                'consistency' => 'NOT_ESTABLISHED',
                'transactionOutcome' => 'NOT_OWNED',
                'connectionObservation' => 'ACTIVE_OBSERVED',
                'hostAction' => 'RESOLVE_HOST_SCOPE',
                'failureStage' => 'READ',
                'cleanupStatus' => 'CONFIRMED',
            ] + array_slice(self::SUCCESS_OWNED, 7), $this->receipt($attempt));
            self::assertTrue($reader->inTransaction(), 'The Host scope is left to the Host.');
            self::assertSame('51', $this->scalar($reader, "SELECT score FROM `$table` WHERE tenant_id = 2"), 'The Host write is still pending in its own session.');
            self::assertSame('50', $this->scalar($this->rootConnection(), "SELECT score FROM `$table` WHERE tenant_id = 2"), 'An observer does not see the pending Host write.');
        } finally {
            $reader->exec('ROLLBACK');
            $reader->exec('SET SESSION autocommit = 1');
        }

        $ledger = $this->ledgerBetween($relay, "SELECT 'attempt-begin'", "SELECT 'attempt-end'");
        self::assertSame([], self::controlCommands($ledger['during']), 'No transaction control on the Host-managed path.');
        self::assertContains('COMMAND SELECT CONNECTION_ID()', $ledger['during'], 'The same session was inspected after the failure.');
        self::assertNotSame([], self::controlCommands($ledger['before']), 'Negative control: the ledger records the Host control commands.');
    }

    /** A Host connection killed during the read: the released cursor alone never justifies RESOLVE_HOST_SCOPE. */
    public function testHostConnectionKilledDuringTheReadStopsTheConnection(): void
    {
        [$query, $config, $request] = $this->streamingFixture();
        $reader = $this->nativeConnection([\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => false]);
        $session = $this->scalar($reader, 'SELECT CONNECTION_ID()');
        self::assertTrue($reader->beginTransaction());
        $root = $this->rootConnection();
        $attempt = new PdoPageReadAttempt(PageReadPolicyEnum::SnapshotOrHostTransaction);
        $rows = 0;
        $page = null;

        $failure = $this->thrownBy(function () use ($attempt, $reader, $query, $request, $config, $root, $session, &$rows, &$page): void {
            $page = $attempt->run($reader, $query, $request, $config, static function (array $row) use ($root, $session, &$rows): array {
                if (++$rows === 1) {
                    $root->exec("KILL CONNECTION $session");
                }

                return $row;
            });
        });

        self::assertInstanceOf(PDOException::class, $failure, 'The original driver failure escapes unchanged.');
        self::assertNull($page);
        $receipt = $this->receipt($attempt);
        self::assertSame([
            'scope' => 'HOST_MANAGED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => 'NOT_OWNED',
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => 'READ',
            'failureSqlState' => $failure->errorInfo[0] ?? null,
            'failureDriverCode' => $failure->errorInfo[1] ?? null,
        ], array_intersect_key($receipt, array_flip(['scope', 'consistency', 'transactionOutcome', 'connectionObservation', 'hostAction', 'failureStage', 'failureSqlState', 'failureDriverCode'])));
    }

    /** A lost post-read confirmation in the Host-managed state never returns the page. */
    public function testHostLostPostReadConfirmationReturnsNoPage(): void
    {
        [$admin, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($admin, $table);
        $reader = $this->nativeConnection();
        $session = $this->scalar($reader, 'SELECT CONNECTION_ID()');
        self::assertTrue($reader->beginTransaction());
        $reader->exec("UPDATE `$table` SET score = score + 1 WHERE tenant_id = 2");
        $root = $this->rootConnection();
        $attempt = new PdoPageReadAttempt(PageReadPolicyEnum::SnapshotOrHostTransaction);
        $rows = 0;
        $page = null;

        // Buffered rows are already local: the read completes, then the session is lost before the check.
        $failure = $this->thrownBy(function () use ($attempt, $reader, $table, $root, $session, &$rows, &$page): void {
            $page = $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static function (array $row) use ($root, $session, &$rows): array {
                if (++$rows === 2) {
                    $root->exec("KILL CONNECTION $session");
                }

                return $row;
            });
        });

        self::assertInstanceOf(PDOException::class, $failure);
        self::assertNull($page, 'No ordinary page without the required observation.');
        self::assertSame([
            'scope' => 'HOST_MANAGED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => 'NOT_OWNED',
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => 'READ',
            'cleanupStatus' => 'NOT_NEEDED',
            'failureSqlState' => 'HY000',
            'failureDriverCode' => $failure->errorInfo[1] ?? null,
        ] + array_slice(self::SUCCESS_OWNED, 9), $this->receipt($attempt));
        self::assertContains($failure->errorInfo[1] ?? null, [2006, 2013]);
        self::assertSame('50', $this->scalar($root, "SELECT score FROM `$table` WHERE tenant_id = 2"), 'The killed Host scope never committed its write.');
    }

    /** An admitted active Host scope that ended during the read is not a normal completion. */
    public function testHostScopeThatEndedDuringTheReadIsNotANormalCompletion(): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        self::assertTrue($reader->beginTransaction());
        $attempt = new PdoPageReadAttempt(PageReadPolicyEnum::SnapshotOrHostTransaction);
        $ended = false;
        $page = null;

        // Deliberate Host contract breach on buffered rows, to end the Host scope mid-read.
        $failure = $this->thrownBy(function () use ($attempt, $reader, $table, &$ended, &$page): void {
            $page = $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static function (array $row) use ($reader, &$ended): array {
                if (! $ended) {
                    $ended = $reader->commit();
                }

                return $row;
            });
        });

        self::assertInstanceOf(PaginationExecutionException::class, $failure);
        self::assertNull($page);
        self::assertSame([
            'scope' => 'HOST_MANAGED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => 'NOT_OWNED',
            'connectionObservation' => 'IDLE_OBSERVED',
            'hostAction' => 'RESOLVE_HOST_SCOPE',
            'failureStage' => 'READ',
        ] + array_slice(self::SUCCESS_OWNED, 6), $this->receipt($attempt));
        self::assertFalse($reader->inTransaction());
    }

    /** PDO::connect() returns the exact Pdo\Mysql class, which is admitted. */
    public function testPdoConnectMysqlSubclassIsAdmitted(): void
    {
        [$admin, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($admin, $table);
        $reader = PDO::connect('mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE'), self::setting('USER'), self::setting('PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame(\Pdo\Mysql::class, $reader::class);
        $attempt = new PdoPageReadAttempt();

        $page = $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row);

        self::assertSame([4, 3], [$page->total, $page->filtered]);
        self::assertSame(self::SUCCESS_OWNED, $this->receipt($attempt));
    }

    /** @return iterable<string, array{array<int, mixed>}> */
    public static function ineligibleNativeAttributes(): iterable
    {
        yield 'persistent connection' => [[PDO::ATTR_PERSISTENT => true]];
        yield 'silent error mode' => [[PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]];
        yield 'warning error mode' => [[PDO::ATTR_ERRMODE => PDO::ERRMODE_WARNING]];
        yield 'custom statement class' => [[PDO::ATTR_STATEMENT_CLASS => [PageReadSelectiveCloseStatement::class]]];
    }

    /**
     * Each locally ineligible attribute of a native PDO is refused before any
     * SQL: the session Questions counter moves only for the test's own probe.
     *
     * @param array<int, mixed> $attributes
     */
    #[DataProvider('ineligibleNativeAttributes')]
    public function testIneligibleNativeAttributeIsRefusedBeforeAnySql(array $attributes): void
    {
        PageReadSelectiveCloseStatement::reset('', false);
        [$admin, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($admin, $table);
        $reader = $this->nativeConnection($attributes);
        $before = $this->questions($reader);
        $attempt = new PdoPageReadAttempt(PageReadPolicyEnum::SnapshotOrHostTransaction);
        $mapped = 0;

        $failure = $this->thrownBy(function () use ($attempt, $reader, $table, &$mapped): void {
            $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static function (array $row) use (&$mapped): array {
                ++$mapped;

                return $row;
            });
        });

        self::assertSame(1, $this->questions($reader) - $before, 'Only the probe itself reached the server.');
        self::assertInstanceOf(InvalidPaginationQueryException::class, $failure);
        self::assertSame(0, $mapped);
        self::assertSame([
            'scope' => 'NOT_ADMITTED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => 'NOT_STARTED',
            'connectionObservation' => 'NOT_OBSERVED',
            'hostAction' => 'NONE',
            'failureStage' => 'ADMISSION',
        ] + array_slice(self::SUCCESS_OWNED, 6), $this->receipt($attempt));
    }

    /** @return iterable<string, array{string, string}> */
    public static function withheldControlReplies(): iterable
    {
        yield 'SET executed, reply withheld' => ['SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'NOT_STARTED'];
        yield 'START executed, reply withheld' => ['START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY', 'UNKNOWN'];
    }

    /**
     * Controlled live-session seam: the server runs SET or START, acknowledges it
     * with a real OK and stays connected, but that OK is withheld until the client gives up. The
     * attempt dispatches nothing more: no retry, no end and no fallback.
     */
    #[DataProvider('withheldControlReplies')]
    public function testUnacknowledgedControlOnARetainedServerSessionSendsNothingMore(string $target, string $outcome): void
    {
        [$admin, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($admin, $table);
        $relay = $this->relay($target, 'withhold-reply');
        $attempt = new PdoPageReadAttempt();
        // The client gives up on the withheld reply after two seconds; the server session lives on.
        $previous = ini_get('mysqlnd.net_read_timeout');
        ini_set('mysqlnd.net_read_timeout', '2');
        try {
            $reader = $this->relayed($relay);
            $session = $this->scalar($reader, 'SELECT CONNECTION_ID()');
            $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));
        } finally {
            ini_set('mysqlnd.net_read_timeout', $previous === false ? '86400' : $previous);
        }

        self::assertInstanceOf(PDOException::class, $failure);
        self::assertSame([
            'scope' => 'OWNED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => $outcome,
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => $outcome === 'UNKNOWN' ? 'START' : 'SET_ISOLATION',
            'cleanupStatus' => $outcome === 'UNKNOWN' ? 'UNCONFIRMED' : 'NOT_NEEDED',
            'failureSqlState' => $failure->errorInfo[0] ?? null,
            'failureDriverCode' => $failure->errorInfo[1] ?? null,
        ] + array_slice(self::SUCCESS_OWNED, 9), $this->receipt($attempt));
        $lines = [];
        while (($line = $relay->readLine(12.0)) !== 'SERVER OK WITHHELD') {
            $lines[] = $line;
        }
        // The relay fails unless the withheld reply is the real server OK for the target.
        self::assertSame('COMMAND ' . $target, end($lines), 'The target reached the live server session last and was acknowledged.');
        self::assertSame(1, (int) $this->scalar($this->rootConnection(), "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = $session"), 'The server session is still alive.');
        $relay->writeLine('RELEASE');
        $later = [];
        while (($line = $relay->readLine(12.0)) !== 'SERVER SESSION RELEASED') {
            if ($line !== 'COMMAND #01' && $line !== 'CLIENT CLOSED') {
                $later[] = $line;
            }
        }
        self::assertSame([], $later, 'No command, retry or end followed the unacknowledged control.');
    }

    /** Negative control: a real server error to the withheld target fails the fixture instead of passing as an acknowledgement. */
    public function testWithheldReplySeamRejectsAServerError(): void
    {
        [$admin, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($admin, $table);
        $relay = $this->relay('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'withhold-reply');
        $previous = ini_get('mysqlnd.net_read_timeout');
        ini_set('mysqlnd.net_read_timeout', '2');
        try {
            $reader = $this->relayed($relay);
            $reader->exec('SET SESSION autocommit = 0');
            $reader->exec("UPDATE `$table` SET score = score + 1 WHERE tenant_id = 2");
            // The open implicit transaction makes the server reject the next-transaction setting (1568).
            $this->thrownBy(static fn() => $reader->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'));
        } finally {
            ini_set('mysqlnd.net_read_timeout', $previous === false ? '86400' : $previous);
        }

        $relayFailure = $this->thrownBy(static function () use ($relay): void {
            while ($relay->readLine(12.0) !== 'SERVER OK WITHHELD') {
                // Consume the ledger until the fixture either withholds an OK or fails.
            }
        });
        self::assertStringContainsString('did not acknowledge the withheld target command', $relayFailure->getMessage());
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function engineReleaseFailures(): iterable
    {
        yield 'owned, close returns false' => [true, false];
        yield 'owned, close throws' => [true, true];
        yield 'Host-managed, close returns false' => [false, false];
        yield 'Host-managed, close throws' => [false, true];
    }

    /**
     * Synthetic seam on the real tracked read path: the engine's own count
     * cursor release fails. The receipt names CURSOR_RELEASE as the first
     * failure, the close is never attempted again, no second error is made
     * up, and no end or probe follows.
     */
    #[DataProvider('engineReleaseFailures')]
    public function testEngineCursorReleaseFailureIsTheFirstFailure(bool $owned, bool $throw): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        $session = $this->scalar($reader, 'SELECT CONNECTION_ID()');
        if (! $owned) {
            self::assertTrue($reader->beginTransaction());
        }
        PageReadSelectiveCloseStatement::reset('AS filtered_count', $throw);
        $reader->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PageReadSelectiveCloseStatement::class]);
        [$evidence, $failure] = $this->invokeReadPath($reader, $table, $owned, $session, static fn(array $row): array => $row);
        $reader->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        $closes = PageReadSelectiveCloseStatement::$closes;
        $receipt = $evidence->settle()->jsonSerialize();

        try {
            if ($throw) {
                self::assertInstanceOf(PDOException::class, $failure);
            } else {
                self::assertInstanceOf(PaginationExecutionException::class, $failure);
                self::assertSame('Could not release snapshot read resources.', $failure->getMessage());
            }
            self::assertSame([
                'scope' => $owned ? 'OWNED' : 'HOST_MANAGED',
                'consistency' => 'NOT_ESTABLISHED',
                'transactionOutcome' => $owned ? 'UNKNOWN' : 'NOT_OWNED',
                'connectionObservation' => 'UNCONFIRMED',
                'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
                'failureStage' => 'CURSOR_RELEASE',
                'cleanupStatus' => 'UNCONFIRMED',
                'failureSqlState' => $throw ? 'HY000' : null,
                'failureDriverCode' => $throw ? 2014 : null,
                'cleanupFailureStage' => null,
                'cleanupSqlState' => null,
                'cleanupDriverCode' => null,
            ], $receipt);
            self::assertCount(1, array_filter($closes, static fn(string $sql): bool => str_contains($sql, 'AS filtered_count')), 'The failed close is never retried.');
            self::assertCount($owned ? 1 : 0, array_filter($closes, static fn(string $sql): bool => $sql === 'SELECT CONNECTION_ID()'), 'Only the start confirmation ran: no probe follows an unconfirmed release.');
            self::assertTrue($reader->inTransaction(), 'No end statement was sent.');
        } finally {
            $reader->exec('ROLLBACK');
        }
    }

    /** A mapper failure is primary; the failed data-cursor release is the first, latched cleanup failure. */
    public function testDataCursorReleaseFailureAfterAMapperFailureIsLatchedAsCleanup(): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        $session = $this->scalar($reader, 'SELECT CONNECTION_ID()');
        PageReadSelectiveCloseStatement::reset('SELECT id, tenant_id', true);
        $reader->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PageReadSelectiveCloseStatement::class]);
        $primary = new RuntimeException('mapper rejected the row');
        [$evidence, $failure] = $this->invokeReadPath($reader, $table, true, $session, static fn(array $row): never => throw $primary);
        $reader->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);

        try {
            self::assertSame($primary, $failure);
            self::assertSame([
                'scope' => 'OWNED',
                'consistency' => 'NOT_ESTABLISHED',
                'transactionOutcome' => 'UNKNOWN',
                'connectionObservation' => 'UNCONFIRMED',
                'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
                'failureStage' => 'READ',
                'cleanupStatus' => 'UNCONFIRMED',
                'failureSqlState' => null,
                'failureDriverCode' => null,
                'cleanupFailureStage' => 'CURSOR_RELEASE',
                'cleanupSqlState' => 'HY000',
                'cleanupDriverCode' => 2014,
            ], $evidence->settle()->jsonSerialize());
            self::assertCount(1, array_filter(PageReadSelectiveCloseStatement::$closes, static fn(string $sql): bool => str_contains($sql, 'SELECT id, tenant_id')));
            self::assertTrue($reader->inTransaction(), 'No ROLLBACK after an unconfirmed release.');
        } finally {
            $reader->exec('ROLLBACK');
        }
    }

    /** Product-like soft delete committed between page statements is invisible to the owned snapshot. */
    public function testSoftDeleteDuringTheReadStaysOutsideTheSnapshot(): void
    {
        [$admin, $table] = $this->connectWithPaginationTable();
        $original = $this->insertMultiTenantDataset($admin, $table);
        $relay = $this->relay('UPDATE', 'page-read-barrier', $table, 'soft-delete');
        $reader = $this->relayed($relay);
        $reader->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $attempt = new PdoPageReadAttempt();

        $page = $attempt->run($reader, $this->descriptor($table), new PageRequest(1, 10, 'id', 'ASC'), $this->config(), static fn(array $row): array => $row);

        self::assertSame('BARRIER WRITE COMMITTED', $relay->readLine(12.0));
        self::assertSame([4, 3], [$page->total, $page->filtered]);
        self::assertSame(array_slice($original, 0, 3), array_map(static fn(mixed $id): int => is_numeric($id) ? (int) $id : 0, array_column($page->data, 'id')));
        self::assertSame(self::SUCCESS_OWNED, $this->receipt($attempt));
        self::assertFalse($reader->inTransaction());
        self::assertSame('2026-02-01 00:00:00.000000', $this->scalar($this->rootConnection(), "SELECT deleted_at FROM `$table` WHERE name = 'Beta'"), 'An observer sees the committed soft delete.');
        $after = (new PdoPaginator())->paginate($reader, $this->descriptor($table), new PageRequest(1, 10, 'id', 'ASC'), $this->config(), static fn(array $row): array => $row);
        self::assertSame([3, 2], [$after->total, $after->filtered]);
    }

    /** @return iterable<string, array{PageRequest}> */
    public static function softDeleteParityRequests(): iterable
    {
        yield 'first page' => [new PageRequest(1, 2, 'id', 'ASC')];
        yield 'last page' => [new PageRequest(2, 2, 'score', 'DESC')];
        yield 'beyond the last page' => [new PageRequest(9, 2, 'created_at', 'DESC')];
    }

    /** A Product-like soft-delete-only predicate gives the same page as the raw paginator. */
    #[DataProvider('softDeleteParityRequests')]
    public function testSoftDeletePredicateMatchesTheRawPaginator(PageRequest $request): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        $reader->exec("UPDATE `$table` SET deleted_at = '2026-02-01 00:00:00.000000' WHERE name = 'Beta'");
        $descriptor = new PdoPaginationQueryDescriptor(
            "SELECT COUNT(*) FROM `$table` WHERE deleted_at IS NULL",
            [],
            "SELECT COUNT(*) FROM `$table` WHERE deleted_at IS NULL AND category = :category_count",
            ['category_count' => 'book'],
            "SELECT id, name, score, created_at FROM `$table` WHERE deleted_at IS NULL AND category = :category_data",
            ['category_data' => 'book'],
        );
        $mapper = static fn(array $row): array => ['id' => is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0, 'name' => $row['name'] ?? null];
        $attempt = new PdoPageReadAttempt();

        $raw = (new PdoPaginator())->paginate($reader, $descriptor, $request, $this->config(), $mapper);
        $page = $attempt->run($reader, $descriptor, $request, $this->config(), $mapper);

        self::assertSame([4, 3], [$page->total, $page->filtered], 'Deleted rows are outside both counts.');
        self::assertSame(json_encode($raw, JSON_THROW_ON_ERROR), json_encode($page, JSON_THROW_ON_ERROR));
        self::assertNotContains('Beta', array_column($page->data, 'name'));
        self::assertSame(self::SUCCESS_OWNED, $this->receipt($attempt));
        self::assertFalse($reader->inTransaction());
    }

    /** @return iterable<string, array{PageRequest}> */
    public static function parityRequests(): iterable
    {
        yield 'default' => [new PageRequest()];
        yield 'second page of two' => [new PageRequest(2, 2, 'id', 'ASC')];
        yield 'page beyond the last resets' => [new PageRequest(99, 2, 'score', 'DESC')];
        yield 'per page clamped' => [new PageRequest('1', '0', 'created_at', 'asc')];
        yield 'unlisted sort falls back' => [new PageRequest(1, 10, 'name', 'sideways')];
    }

    /** Same page, DTO and JSON as the raw paginator on a quiet table. */
    #[DataProvider('parityRequests')]
    public function testPageMatchesTheRawPaginator(PageRequest $request): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        $mapper = static fn(array $row): array => ['id' => is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0, 'name' => $row['name'] ?? null];

        $raw = (new PdoPaginator())->paginate($reader, $this->descriptor($table), $request, $this->config(), $mapper);
        $page = (new PdoPageReadAttempt())->run($reader, $this->descriptor($table), $request, $this->config(), $mapper);

        self::assertSame(json_encode($raw, JSON_THROW_ON_ERROR), json_encode($page, JSON_THROW_ON_ERROR));
        self::assertEquals($raw, $page);
    }

    public function testEmptyFilterSkipsTheDataQueryAndStillSettles(): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        $attempt = new PdoPageReadAttempt();

        $page = $attempt->run($reader, $this->descriptor($table, filtered: ['tenant_filtered' => 9, 'active_filtered' => true]), new PageRequest(), $this->config(), static fn(array $row): never => throw new LogicException('No row must be mapped.'));

        self::assertSame([4, 0, []], [$page->total, $page->filtered, $page->data]);
        self::assertSame(self::SUCCESS_OWNED, $this->receipt($attempt));
    }

    /**
     * A table whose single page is larger than the socket buffers, so the
     * server is still streaming when the mapper interrupts it on the first row.
     *
     * @return array{PdoPaginationQueryDescriptor, PaginationConfig, PageRequest}
     */
    private function streamingFixture(): array
    {
        $root = $this->rootConnection();
        $table = 'it_pagination_' . bin2hex(random_bytes(6));
        $root->exec("CREATE TABLE `$table` (id INT UNSIGNED NOT NULL PRIMARY KEY, pad VARCHAR(1000) NOT NULL) ENGINE=InnoDB");
        $this->streamingTables[] = $table;
        $root->exec(self::engine() === 'mariadb' ? 'SET SESSION max_recursive_iterations = 10000' : 'SET SESSION cte_max_recursion_depth = 10000');
        $root->exec("INSERT INTO `$table` (id, pad) WITH RECURSIVE seq(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM seq WHERE n < 6000) SELECT n, REPEAT('x', 1000) FROM seq");

        return [
            new PdoPaginationQueryDescriptor("SELECT COUNT(*) FROM `$table`", [], "SELECT COUNT(*) FROM `$table`", [], "SELECT id, pad FROM `$table`", []),
            new PaginationConfig(new SortWhitelist(['id' => 'id']), 'id', SortDirectionEnum::Asc, 'id', SortDirectionEnum::Asc, 6000, 1, 6000),
            new PageRequest(1, 6000, 'id', 'ASC'),
        ];
    }

    /**
     * Library frames, along the whole previous chain, whose ordinary arguments
     * carry a driver object directly, inside ordinary arrays, or inside a
     * SensitiveParameterValue. Arbitrary object graphs are out of scope.
     *
     * @return list<string>
     */
    private function driverFrames(Throwable $failure): array
    {
        $found = [];
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            foreach ($current->getTrace() as $frame) {
                $data = (array) $frame;
                $class = $data['class'] ?? null;
                if (! is_string($class) || ! str_starts_with($class, 'Maatify\\PhpPersistence\\') || str_starts_with($class, 'Maatify\\PhpPersistence\\Tests\\')) {
                    continue;
                }
                if (self::carriesDriver($data['args'] ?? [])) {
                    $found[] = $class . '::' . $frame['function'];
                }
            }
        }

        return $found;
    }

    private static function carriesDriver(mixed $value, int $depth = 0): bool
    {
        if ($value instanceof SensitiveParameterValue) {
            return self::carriesDriver($value->getValue(), $depth + 1);
        }
        if ($value instanceof PDO || $value instanceof PDOStatement) {
            return true;
        }
        if (is_array($value) && $depth < 16) {
            foreach ($value as $item) {
                if (self::carriesDriver($item, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function questions(PDO $pdo): int
    {
        $statement = $pdo->query("SHOW SESSION STATUS LIKE 'Questions'");
        self::assertInstanceOf(PDOStatement::class, $statement);
        $row = $statement->fetch(PDO::FETCH_NUM);
        $statement->closeCursor();
        self::assertIsArray($row);

        return is_numeric($row[1] ?? null) ? (int) $row[1] : -1;
    }

    /**
     * Reads the relay command ledger up to the end marker.
     *
     * @return array{before: list<string>, during: list<string>}
     */
    private function ledgerBetween(PartnerProcess $relay, string $begin, string $end): array
    {
        $ledger = ['before' => [], 'during' => []];
        $part = 'before';
        while (($line = $relay->readLine(12.0)) !== 'COMMAND ' . $end) {
            if ($line === 'COMMAND ' . $begin) {
                $part = 'during';

                continue;
            }
            $ledger[$part][] = $line;
        }

        return $ledger;
    }

    /**
     * @param list<string> $ledger
     * @return list<string>
     */
    private static function controlCommands(array $ledger): array
    {
        return array_values(array_filter($ledger, static fn(string $line): bool => preg_match('/\ACOMMAND (START|BEGIN|SET|COMMIT|ROLLBACK|XA|SAVEPOINT|RELEASE|LOCK|UNLOCK)\b/i', $line) === 1
            || in_array($line, ['COMMAND #11', 'COMMAND #1f'], true)));
    }

    /**
     * Runs the private owned or Host-managed read path on a connection whose
     * statement class is a synthetic seam. Admission is bypassed on purpose.
     *
     * @param callable(array<string, mixed>): (array<array-key, mixed>|object) $mapper
     * @return array{PageReadEvidence, Throwable}
     */
    private function invokeReadPath(PDO $reader, string $table, bool $owned, string $session, callable $mapper): array
    {
        $evidence = new PageReadEvidence();
        $arguments = [
            new PaginationConnection($reader, true),
            $this->descriptor($table),
            new PageRequest(),
            $this->config(),
            $mapper,
            new SnapshotReadResources(static fn(string $message): Throwable => new PaginationExecutionException($message)),
            $evidence,
            $session,
        ];
        if (! $owned) {
            $arguments[] = true;
        }
        $method = new ReflectionMethod(PageReadAttemptExecution::class, $owned ? 'readOwned' : 'readHostManaged');
        $failure = $this->thrownBy(static fn() => $method->invoke(new PageReadAttemptExecution(static fn(): PageReadPolicyEnum => PageReadPolicyEnum::SnapshotOrHostTransaction), ...$arguments));

        return [$evidence, $failure];
    }

    /** @return array<string, mixed> */
    private function receipt(PdoPageReadAttempt $attempt): array
    {
        $settlement = $attempt->settlement();
        self::assertNotNull($settlement);

        return $settlement->jsonSerialize();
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

    private function relay(string $target, string $stage, string $table = '', string $action = ''): PartnerProcess
    {
        $relay = PartnerProcess::start(array_values(array_filter([PHP_BINARY, dirname(__DIR__) . '/Support/SnapshotEndResponseProxy.php', $target, $stage, $table, $action], static fn(string $part): bool => $part !== '')));
        $this->relays[] = $relay;

        return $relay;
    }

    /** @param array<int, mixed> $options */
    private function relayed(PartnerProcess $relay, array $options = []): PDO
    {
        $ready = $relay->readLine(12.0);
        if (preg_match('/\AREADY 127\.0\.0\.1:([0-9]+)\z/', $ready, $endpoint) !== 1) {
            self::fail('The test relay did not start.');
        }

        return new PDO('mysql:host=127.0.0.1;port=' . $endpoint[1] . ';dbname=' . self::setting('DATABASE'), self::setting('USER'), self::setting('PASSWORD'), $options + [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 8,
        ]);
    }

    /**
     * An exact native PDO with the suite's settings plus $options. Not tracked:
     * each test ends any transaction it starts on it.
     *
     * @param array<int, mixed> $options
     */
    private function nativeConnection(array $options = []): PDO
    {
        return new PDO('mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE'), self::setting('USER'), self::setting('PASSWORD'), $options + [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 10,
        ]);
    }

    /** Session default isolation under either variable name (MariaDB 10.11 has only tx_isolation). */
    private function sessionIsolation(PDO $pdo): string
    {
        $statement = $pdo->query("SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')");
        self::assertInstanceOf(PDOStatement::class, $statement);
        $values = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as $row) {
            if (is_array($row) && is_string($row[1] ?? null)) {
                $values[$row[1]] = true;
            }
        }
        self::assertCount(1, $values);

        return (string) array_key_first($values);
    }

    /** The fixture's privileged account, used only to interrupt the reader. */
    private function rootConnection(): PDO
    {
        return new PDO('mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE'), 'root', self::setting('ADMIN_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
