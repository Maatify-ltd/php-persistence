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
use Maatify\PhpPersistence\Pagination\Repository\PageReadEvidence;
use Maatify\PhpPersistence\Pagination\Repository\PaginationConnection;
use Maatify\PhpPersistence\Pagination\Repository\PaginationStatement;
use Maatify\PhpPersistence\Pagination\Repository\PdoPageReadAttempt;
use Maatify\PhpPersistence\Pagination\Repository\PdoPaginator;
use Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException;
use Maatify\PhpPersistence\Pagination\Repository\SnapshotReadResources;
use Maatify\PhpPersistence\Tests\Integration\Support\PartnerProcess;
use Maatify\PhpPersistence\Tests\Support\Pagination\PageReadFalseCloseStatement;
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

    /** @return iterable<string, array{string, string, string, string}> */
    public static function lostControlReplies(): iterable
    {
        $set = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';
        $start = 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY';
        $commit = 'COMMIT AND NO CHAIN NO RELEASE';
        yield 'SET not forwarded' => [$set, 'before', 'SET_ISOLATION', 'NOT_STARTED'];
        yield 'SET executed, reply lost' => [$set, 'after', 'SET_ISOLATION', 'NOT_STARTED'];
        yield 'SET acknowledged, then START lost' => [$set, 'after-ack', 'START', 'UNKNOWN'];
        yield 'START not forwarded' => [$start, 'before', 'START', 'UNKNOWN'];
        yield 'START executed, reply lost' => [$start, 'after', 'START', 'UNKNOWN'];
        yield 'START acknowledged, confirmation lost' => [$start, 'after-ack', 'CONFIRM_START', 'UNKNOWN'];
        yield 'COMMIT not forwarded' => [$commit, 'before', 'COMMIT', 'UNKNOWN'];
        yield 'COMMIT executed, reply lost' => [$commit, 'after', 'COMMIT', 'UNKNOWN'];
        yield 'COMMIT acknowledged, post-check lost' => [$commit, 'after-ack', 'CONFIRM_AFTER_END', 'COMMITTED'];
    }

    /** No page, no blind end and no retry after a lost control reply. Acknowledged evidence is kept. */
    #[DataProvider('lostControlReplies')]
    public function testLostControlReplyNeverReturnsAPage(string $target, string $stage, string $failureStage, string $outcome): void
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
            'cleanupStatus' => 'NOT_NEEDED',
            'failureSqlState' => 'HY000',
            'failureDriverCode' => $code,
        ] + array_slice(self::SUCCESS_OWNED, 9), $this->receipt($attempt));
        self::assertContains($relay->readLine(12.0), ['COMMAND NOT FORWARDED', 'SERVER OK WITHHELD', 'SERVER OK FORWARDED']);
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

        (new ReflectionMethod(PdoPageReadAttempt::class, 'rollBackAfterReadFailure'))
            ->invoke(new PdoPageReadAttempt(), new PaginationConnection($reader), $resources, $evidence, $session);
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

        self::assertNull($attempt->settlement());
        $page = $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), function (array $row) use ($attempt, $reader, $table, &$reentry): array {
            if ($reentry === null) {
                self::assertNull($attempt->settlement(), 'The receipt is null while the attempt runs.');
                $reentry = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));
            }

            return $row;
        });
        $receipt = $attempt->settlement();

        self::assertInstanceOf(LogicException::class, $reentry);
        self::assertSame(3, $page->filtered);
        self::assertSame(self::SUCCESS_OWNED, $this->receipt($attempt));
        self::assertInstanceOf(LogicException::class, $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row)));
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

    /** @return list<string> Library frames whose ordinary arguments carry a driver object or a recoverable wrapper of one. */
    private function driverFrames(Throwable $failure): array
    {
        $found = [];
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            foreach ($current->getTrace() as $frame) {
                $data = (array) $frame;
                $class = $data['class'] ?? null;
                if (! is_string($class) || ! str_starts_with($class, 'Maatify\\PhpPersistence\\Pagination\\')) {
                    continue;
                }
                foreach ($data['args'] ?? [] as $argument) {
                    $value = $argument instanceof SensitiveParameterValue ? $argument->getValue() : $argument;
                    if ($value instanceof PDO || $value instanceof PDOStatement) {
                        $found[] = $class . '::' . $frame['function'];
                    }
                }
            }
        }

        return $found;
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
