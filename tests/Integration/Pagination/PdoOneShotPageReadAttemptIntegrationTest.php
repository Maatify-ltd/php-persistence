<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Pagination;

use Error;
use LogicException;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Enum\PageReadPolicyEnum;
use Maatify\PhpPersistence\Pagination\Exception\InvalidPaginationQueryException;
use Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException;
use Maatify\PhpPersistence\Pagination\Exception\PaginationLifecycleException;
use Maatify\PhpPersistence\Pagination\Repository\PdoOneShotPageReadAttempt;
use Maatify\PhpPersistence\Pagination\Repository\PdoPageReadAttempt;
use Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\HostRaisedPdoException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use SensitiveParameterValue;
use Throwable;

/**
 * Real-database scenarios for PdoOneShotPageReadAttempt and the deprecated
 * PdoPageReadAttempt over their shared engine (#136 U3). The old class keeps
 * its full historical evidence in PdoPageReadAttemptIntegrationTest; this
 * suite runs the same representative Owned and Host-managed scenarios through
 * both facades and compares the observable payload and receipt, so engine
 * parity is demonstrated at runtime and not by type alone.
 */
final class PdoOneShotPageReadAttemptIntegrationTest extends PaginationIntegrationTestCase
{
    /** @return iterable<string, array{class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt>, class-string<Throwable>}> */
    public static function facades(): iterable
    {
        yield 'new' => [PdoOneShotPageReadAttempt::class, PaginationLifecycleException::class];
        yield 'legacy' => [PdoPageReadAttempt::class, LogicException::class];
    }

    /**
     * @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class
     * @param class-string<Throwable> $refusal
     */
    #[DataProvider('facades')]
    public function testOwnedReadReturnsTheMappedPageAndSettlesCommitted(string $class, string $refusal): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        $attempt = new $class();

        self::assertNull($attempt->settlement());
        $page = $attempt->run(
            $reader,
            $this->descriptor($table),
            new PageRequest(1, 2, 'id', 'ASC'),
            $this->config(),
            static fn(array $row): array => ['name' => $row['name'], 'score' => $row['score'], 'category' => $row['category'], 'code' => $row['nullable_code']],
        );

        // The mapped rows, their order and the navigation metadata are the payload; a count alone could pass with wrong rows.
        $expected = [
            'data' => [
                ['name' => 'Alpha', 'score' => 10, 'category' => 'book', 'code' => null],
                ['name' => 'Beta', 'score' => 10, 'category' => 'book', 'code' => 'B'],
            ],
            'pagination' => ['page' => 1, 'per_page' => 2, 'total' => 4, 'filtered' => 3, 'total_pages' => 2, 'has_next' => true, 'has_previous' => false, 'sort_by' => 'id', 'sort_direction' => 'ASC'],
        ];
        self::assertSame($expected, $page->toArray());
        self::assertSame('OWNED', $this->field($attempt, 'scope'));
        self::assertSame('SINGLE_SNAPSHOT', $this->field($attempt, 'consistency'));
        self::assertSame('COMMITTED', $this->field($attempt, 'transactionOutcome'));
        self::assertSame('IDLE_OBSERVED', $this->field($attempt, 'connectionObservation'));
        self::assertSame('NONE', $this->field($attempt, 'hostAction'));
        self::assertFalse($reader->inTransaction());
    }

    /** Both facades produce the identical payload and receipt for the same Host-managed scenario. */
    public function testHostManagedReadIsIdenticalThroughBothFacades(): void
    {
        $observed = [];
        foreach ([PdoPageReadAttempt::class, PdoOneShotPageReadAttempt::class] as $class) {
            [$reader, $table] = $this->connectWithPaginationTable();
            $this->insertMultiTenantDataset($reader, $table);
            self::assertTrue($reader->beginTransaction());
            $attempt = new $class(PageReadPolicyEnum::SnapshotOrHostTransaction);
            $page = $attempt->run($reader, $this->descriptor($table), new PageRequest(1, 2, 'id', 'ASC'), $this->config(), static fn(array $row): array => ['name' => $row['name'], 'score' => $row['score']]);
            self::assertTrue($reader->inTransaction(), 'The Host scope is left to the Host.');
            $reader->rollBack();
            self::assertSame('HOST_MANAGED', $this->field($attempt, 'scope'));
            self::assertSame('NOT_OWNED', $this->field($attempt, 'transactionOutcome'));
            $observed[] = [$page->toArray(), $attempt->settlement()?->jsonSerialize()];
        }

        self::assertSame($observed[0], $observed[1]);
        self::assertSame([['name' => 'Alpha', 'score' => 10], ['name' => 'Beta', 'score' => 10]], $observed[0][0]['data']);
        self::assertSame(4, $observed[0][0]['pagination']['total']);
        self::assertSame(3, $observed[0][0]['pagination']['filtered']);
    }

    /**
     * @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class
     * @param class-string<Throwable> $refusal
     */
    #[DataProvider('facades')]
    public function testStrictPolicyRefusalAndReceiptOnAnActiveHostScope(string $class, string $refusal): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        self::assertTrue($reader->beginTransaction());
        $attempt = new $class();

        $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));
        $reader->rollBack();

        self::assertInstanceOf(InvalidPaginationQueryException::class, $failure);
        self::assertSame('NOT_ADMITTED', $this->field($attempt, 'scope'));
        self::assertSame('NONE', $this->field($attempt, 'hostAction'));
    }

    /**
     * The Throwable is created inside the mapper, while the library frames are
     * live, with exception arguments enabled. It keeps its exact identity and
     * first-error precedence, the owned transaction is rolled back, a
     * refusal-typed external Throwable is not re-typed or replaced, and the
     * library frames that were on the stack carry no driver object.
     *
     * @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class
     * @param class-string<Throwable> $refusal
     */
    #[DataProvider('facades')]
    public function testMapperFailureKeepsIdentityEvenWhenItHasTheRefusalType(string $class, string $refusal): void
    {
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            foreach ([RuntimeException::class, $refusal] as $type) {
                [$reader, $table] = $this->connectWithPaginationTable();
                $this->insertMultiTenantDataset($reader, $table);
                $attempt = new $class();
                $created = null;
                $mapper = static function (array $row) use (&$created, $type): never {
                    $created = new $type('created inside the mapper', 0, new LogicException('previous'));

                    throw $created;
                };

                $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), $mapper));

                self::assertSame($created, $failure);
                self::assertSame($type, $failure::class);
                $frames = $this->libraryFrames($failure);
                self::assertContains($class . '::run', $frames, 'The facade frame was live when the Throwable was created.');
                self::assertContains('Maatify\\PhpPersistence\\Pagination\\Repository\\PageReadAttemptExecution::attempt', $frames);
                self::assertSame([], $this->driverFrames($failure));
                self::assertSame('READ', $this->field($attempt, 'failureStage'));
                self::assertSame('ROLLED_BACK', $this->field($attempt, 'transactionOutcome'));
                self::assertSame('IDLE_OBSERVED', $this->field($attempt, 'connectionObservation'));
                self::assertFalse($reader->inTransaction());
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }
    }

    /**
     * SD-R01, owned scope: a mapper Throwable whose diagnostics cannot be read keeps its
     * identity, the usual rollback still runs, and no driver facts are invented.
     *
     * @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class
     * @param class-string<Throwable> $refusal
     */
    #[DataProvider('facades')]
    public function testOwnedMapperFailureWithUnreadableDiagnosticsKeepsThePrimaryAndRollsBack(string $class, string $refusal): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        $attempt = new $class();
        $primary = new HostRaisedPdoException('host raised');

        $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): never => throw $primary));
        $leaked = $reader->inTransaction();
        if ($leaked) {
            $reader->rollBack(); // A leaked owned transaction would otherwise block the fixture teardown.
        }

        self::assertSame($primary, $failure);
        self::assertSame(0, $primary->accessorReads, 'The mapper Throwable diagnostics are never read.');
        self::assertSame([
            'scope' => 'OWNED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => 'ROLLED_BACK',
            'connectionObservation' => 'IDLE_OBSERVED',
            'hostAction' => 'NONE',
            'failureStage' => 'READ',
            'cleanupStatus' => 'CONFIRMED',
            'failureSqlState' => null,
            'failureDriverCode' => null,
            'cleanupFailureStage' => null,
            'cleanupSqlState' => null,
            'cleanupDriverCode' => null,
        ], $attempt->settlement()?->jsonSerialize());
        self::assertFalse($leaked, 'The owned transaction is rolled back.');
    }

    /**
     * SD-R01, Host-managed scope: the same Throwable keeps its identity and the Host
     * transaction stays under the Host's authority.
     *
     * @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class
     * @param class-string<Throwable> $refusal
     */
    #[DataProvider('facades')]
    public function testHostManagedMapperFailureWithUnreadableDiagnosticsKeepsThePrimaryAndTheHostScope(string $class, string $refusal): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        self::assertTrue($reader->beginTransaction());
        $attempt = new $class(PageReadPolicyEnum::SnapshotOrHostTransaction);
        $primary = new HostRaisedPdoException('host raised');

        try {
            $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): never => throw $primary));

            self::assertSame($primary, $failure);
            self::assertSame(0, $primary->accessorReads, 'The mapper Throwable diagnostics are never read.');
            self::assertSame('HOST_MANAGED', $this->field($attempt, 'scope'));
            self::assertSame('NOT_OWNED', $this->field($attempt, 'transactionOutcome'));
            self::assertSame('READ', $this->field($attempt, 'failureStage'));
            self::assertSame('RESOLVE_HOST_SCOPE', $this->field($attempt, 'hostAction'));
            self::assertSame('CONFIRMED', $this->field($attempt, 'cleanupStatus'));
            self::assertNull($this->field($attempt, 'failureSqlState'));
            self::assertNull($this->field($attempt, 'failureDriverCode'));
            self::assertTrue($reader->inTransaction(), 'The Host scope is left to the Host.');
        } finally {
            if ($reader->inTransaction()) {
                $reader->rollBack();
            }
        }
    }

    /**
     * F146-05, owned scope: a PDOException thrown by the Host mapper with a readable, valid
     * SQLSTATE and code is an external failure. The receipt takes no driver facts from it,
     * the exact object is rethrown, the mapper runs once and the usual rollback still runs.
     *
     * @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class
     * @param class-string<Throwable> $refusal
     */
    #[DataProvider('facades')]
    public function testOwnedMapperPdoExceptionWithReadableDiagnosticsGivesTheReceiptNoDriverFacts(string $class, string $refusal): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        $attempt = new $class();
        $primary = new \PDOException('raised by the mapper');
        $primary->errorInfo = ['23000', 1062, 'Duplicate entry'];
        $calls = 0;
        $mapper = static function (array $row) use ($primary, &$calls): never {
            ++$calls;

            throw $primary;
        };

        $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), $mapper));
        $leaked = $reader->inTransaction();
        if ($leaked) {
            $reader->rollBack(); // A leaked owned transaction would otherwise block the fixture teardown.
        }

        self::assertSame($primary, $failure);
        self::assertSame(1, $calls, 'The mapper is not replayed.');
        self::assertSame([
            'scope' => 'OWNED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => 'ROLLED_BACK',
            'connectionObservation' => 'IDLE_OBSERVED',
            'hostAction' => 'NONE',
            'failureStage' => 'READ',
            'cleanupStatus' => 'CONFIRMED',
            'failureSqlState' => null,
            'failureDriverCode' => null,
            'cleanupFailureStage' => null,
            'cleanupSqlState' => null,
            'cleanupDriverCode' => null,
        ], $attempt->settlement()?->jsonSerialize());
        self::assertFalse($leaked, 'The owned transaction is rolled back.');
    }

    /**
     * F146-05, Host-managed scope: the same mapper PDOException supplies no receipt facts,
     * keeps its identity and leaves the Host transaction to the Host.
     *
     * @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class
     * @param class-string<Throwable> $refusal
     */
    #[DataProvider('facades')]
    public function testHostManagedMapperPdoExceptionWithReadableDiagnosticsGivesTheReceiptNoDriverFacts(string $class, string $refusal): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        self::assertTrue($reader->beginTransaction());
        $attempt = new $class(PageReadPolicyEnum::SnapshotOrHostTransaction);
        $primary = new \PDOException('raised by the mapper');
        $primary->errorInfo = ['40001', 1213, 'Deadlock found'];
        $calls = 0;
        $mapper = static function (array $row) use ($primary, &$calls): never {
            ++$calls;

            throw $primary;
        };

        try {
            $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), $mapper));

            self::assertSame($primary, $failure);
            self::assertSame(1, $calls, 'The mapper is not replayed.');
            self::assertSame('HOST_MANAGED', $this->field($attempt, 'scope'));
            self::assertSame('NOT_OWNED', $this->field($attempt, 'transactionOutcome'));
            self::assertSame('READ', $this->field($attempt, 'failureStage'));
            self::assertSame('RESOLVE_HOST_SCOPE', $this->field($attempt, 'hostAction'));
            self::assertSame('CONFIRMED', $this->field($attempt, 'cleanupStatus'));
            self::assertNull($this->field($attempt, 'failureSqlState'));
            self::assertNull($this->field($attempt, 'failureDriverCode'));
            self::assertTrue($reader->inTransaction(), 'The Host scope is left to the Host.');
        } finally {
            if ($reader->inTransaction()) {
                $reader->rollBack();
            }
        }
    }

    /**
     * F146-06, owned scope: a mapper that returns a value that is neither array nor object
     * reaches the engine's own validator, which refuses it with the package exception. The
     * mapper boundary must not retype it, so no native TypeError escapes, and the receipt
     * carries the Read stage with no driver facts. A TypeError the mapper itself throws is
     * external and keeps its identity.
     *
     * @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class
     * @param class-string<Throwable> $refusal
     */
    #[DataProvider('facades')]
    public function testOwnedInvalidMapperOutputIsRefusedByTheEngineValidatorAndAMapperTypeErrorKeepsItsIdentity(string $class, string $refusal): void
    {
        foreach ([5, null, 'text'] as $value) {
            [$reader, $table] = $this->connectWithPaginationTable();
            $this->insertMultiTenantDataset($reader, $table);
            $attempt = new $class();

            $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), $this->invalidMapper($value)));
            $leaked = $reader->inTransaction(); // Observed before any fixture cleanup.
            $this->emergencyRollback($reader);

            self::assertFalse($leaked, 'The library rolled the owned transaction back.');
            self::assertSame(PaginationExecutionException::class, $failure::class);
            self::assertSame('Pagination mapper must return array or object.', $failure->getMessage());
            $this->assertOwnedReadFailureWithoutDriverFacts($attempt);
        }

        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        $attempt = new $class();
        $primary = new \TypeError('thrown by the mapper');
        $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): never => throw $primary));
        $leaked = $reader->inTransaction(); // Observed before any fixture cleanup.
        $this->emergencyRollback($reader);

        self::assertFalse($leaked, 'The library rolled the owned transaction back.');
        self::assertSame($primary, $failure);
        $this->assertOwnedReadFailureWithoutDriverFacts($attempt);
    }

    /** The owned receipt of a mapper-boundary Read failure: rolled back, idle, no Host action, no driver facts. */
    private function assertOwnedReadFailureWithoutDriverFacts(PdoOneShotPageReadAttempt|PdoPageReadAttempt $attempt): void
    {
        self::assertSame('OWNED', $this->field($attempt, 'scope'));
        self::assertSame('ROLLED_BACK', $this->field($attempt, 'transactionOutcome'));
        self::assertSame('IDLE_OBSERVED', $this->field($attempt, 'connectionObservation'));
        self::assertSame('NONE', $this->field($attempt, 'hostAction'));
        self::assertSame('READ', $this->field($attempt, 'failureStage'));
        self::assertNull($this->field($attempt, 'failureSqlState'));
        self::assertNull($this->field($attempt, 'failureDriverCode'));
        self::assertSame('CONFIRMED', $this->field($attempt, 'cleanupStatus'));
    }

    /** Fixture safety net only; it is never library proof, and the library's own observation is taken first. */
    private function emergencyRollback(PDO $reader): void
    {
        if ($reader->inTransaction()) {
            $reader->rollBack();
        }
    }

    /**
     * F146-06, Host-managed scope: the same invalid mapper output reaches the engine validator
     * and leaves the Host transaction to the Host.
     *
     * @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class
     * @param class-string<Throwable> $refusal
     */
    #[DataProvider('facades')]
    public function testHostManagedInvalidMapperOutputIsRefusedByTheEngineValidator(string $class, string $refusal): void
    {
        foreach ([5, null] as $value) {
            // An independent Host transaction per value: the Host resolves each scope before any further SQL.
            [$reader, $table] = $this->connectWithPaginationTable();
            $this->insertMultiTenantDataset($reader, $table);
            self::assertTrue($reader->beginTransaction());
            $attempt = new $class(PageReadPolicyEnum::SnapshotOrHostTransaction);

            try {
                $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), $this->invalidMapper($value)));
                $stillHostOwned = $reader->inTransaction();

                self::assertSame(PaginationExecutionException::class, $failure::class);
                self::assertSame('Pagination mapper must return array or object.', $failure->getMessage());
                self::assertSame('HOST_MANAGED', $this->field($attempt, 'scope'));
                self::assertSame('NOT_OWNED', $this->field($attempt, 'transactionOutcome'));
                self::assertSame('ACTIVE_OBSERVED', $this->field($attempt, 'connectionObservation'));
                self::assertSame('RESOLVE_HOST_SCOPE', $this->field($attempt, 'hostAction'));
                self::assertSame('READ', $this->field($attempt, 'failureStage'));
                self::assertNull($this->field($attempt, 'failureSqlState'));
                self::assertNull($this->field($attempt, 'failureDriverCode'));
                self::assertSame('CONFIRMED', $this->field($attempt, 'cleanupStatus'));
                self::assertTrue($stillHostOwned, 'The Host scope is left to the Host.');
            } finally {
                // The Host resolves the scope as the receipt requires, before any next SQL.
                $this->emergencyRollback($reader);
            }
        }
    }

    /** A mapper that breaks the declared contract by returning a value that is neither array nor object. */
    private function invalidMapper(mixed $value): callable
    {
        return static fn(array $row): mixed => $value;
    }

    /**
     * @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class
     * @param class-string<Throwable> $refusal
     */
    #[DataProvider('facades')]
    public function testReentryAndRepeatAreRefusedWithoutDriverFramesAndKeepTheOriginalReceipt(string $class, string $refusal): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        [$other] = $this->connectWithPaginationTable();
        $attempt = new $class();
        $reentry = null;
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $page = $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), function (array $row) use ($attempt, $other, $table, &$reentry): array {
                if ($reentry === null) {
                    self::assertNull($attempt->settlement(), 'The receipt is null while the original call runs.');
                    // A different PDO is refused before any I/O and is never covered by the receipt.
                    $reentry = $this->thrownBy(fn() => $attempt->run($other, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));
                }

                return $row;
            });
            $receipt = $attempt->settlement();
            $repeat = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }

        self::assertInstanceOf(Throwable::class, $reentry);
        self::assertSame($refusal, $reentry::class);
        self::assertSame($refusal, $repeat::class);
        self::assertContains($class . '::run', $this->libraryFrames($reentry), 'The refusal was created inside the facade frame.');
        self::assertContains($class . '::run', $this->libraryFrames($repeat));
        self::assertSame([], $this->driverFrames($reentry));
        self::assertSame([], $this->driverFrames($repeat));
        self::assertSame(3, $page->filtered);
        self::assertSame($receipt, $attempt->settlement(), 'A refused call never overwrites the terminal receipt.');
        self::assertSame('OWNED', $this->field($attempt, 'scope'));
        self::assertFalse($other->inTransaction(), 'The other PDO has no transaction. The structural evidence that nothing else happens is that the claim precedes the connection holder.');
        self::assertFalse($reader->inTransaction());
    }

    /**
     * An object allocated without its constructor has an uninitialized readonly
     * policy, which the published class read only when an active or
     * autocommit-off session needed it. An idle session with server autocommit
     * never reads it and is still read in the owned path, and a consumed
     * attempt is not revived. No default policy is invented.
     *
     * @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class
     * @param class-string<Throwable> $refusal
     */
    #[DataProvider('facades')]
    public function testConstructorLessInstanceNeedsThePolicyOnlyWhereThePublishedClassReadIt(string $class, string $refusal): void
    {
        $policy = (new ReflectionClass($class))->getProperty('policy');

        // Idle session with server autocommit: the policy is never read.
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        $bare = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $page = $bare->run($reader, $this->descriptor($table), new PageRequest(1, 2, 'id', 'ASC'), $this->config(), static fn(array $row): array => ['name' => $row['name']]);
        self::assertSame([['name' => 'Alpha'], ['name' => 'Beta']], $page->data);
        self::assertSame('OWNED', $this->field($bare, 'scope'));
        self::assertSame('COMMITTED', $this->field($bare, 'transactionOutcome'));
        self::assertFalse($policy->isInitialized($bare), 'No default policy is invented.');
        $receipt = $bare->settlement();
        $repeat = $this->thrownBy(fn() => $bare->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));
        self::assertSame($refusal, $repeat::class, 'A consumed attempt is not revived.');
        self::assertSame($receipt, $bare->settlement());

        // A first explicit constructor call after consumption initializes the readonly policy but revives nothing.
        $bare->__construct(PageReadPolicyEnum::SnapshotOrHostTransaction);
        self::assertSame(PageReadPolicyEnum::SnapshotOrHostTransaction, $policy->getValue($bare));
        $revived = $this->thrownBy(fn() => $bare->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));
        self::assertSame($refusal, $revived::class, 'Initializing the policy does not revive a consumed attempt.');
        self::assertSame($receipt, $bare->settlement());

        // Active Host transaction and autocommit-off session need the policy before any scope or control.
        // The receipt is the one the published class produced at this edge: nothing was admitted or started
        // and the connection is unconfirmed. This receipt is characterization of the published edge only.
        $expectedReceipt = [
            'scope' => 'NOT_ADMITTED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => 'NOT_STARTED',
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => 'PREFLIGHT',
            'cleanupStatus' => 'UNCONFIRMED',
            'failureSqlState' => null,
            'failureDriverCode' => null,
            'cleanupFailureStage' => null,
            'cleanupSqlState' => null,
            'cleanupDriverCode' => null,
        ];
        foreach (['active', 'autocommit-off'] as $name) {
            [$reader, $table] = $this->connectWithPaginationTable();
            $this->insertMultiTenantDataset($reader, $table);
            if ($name === 'active') {
                self::assertTrue($reader->beginTransaction());
                self::assertTrue($reader->inTransaction(), 'Precondition: an active Host transaction.');
            } else {
                self::assertNotFalse($reader->exec('SET autocommit = 0'));
                self::assertSame('0', $this->scalar($reader, 'SELECT @@autocommit'), 'Precondition: server autocommit is off.');
                self::assertFalse($reader->inTransaction(), 'Precondition: the session is idle.');
            }
            $bare = (new ReflectionClass($class))->newInstanceWithoutConstructor();

            $failure = $this->thrownBy(fn() => $bare->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));

            self::assertInstanceOf(Error::class, $failure, $name);
            self::assertStringContainsString('must not be accessed before initialization', $failure->getMessage(), $name);
            self::assertFalse($policy->isInitialized($bare), $name);
            $consumed = $bare->settlement();
            self::assertNotNull($consumed, $name);
            self::assertSame($expectedReceipt, $consumed->jsonSerialize(), $name);

            $again = $this->thrownBy(fn() => $bare->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));
            self::assertSame($refusal, $again::class, $name . ': the attempt stays consumed.');
            self::assertSame($consumed, $bare->settlement(), $name . ': the receipt identity is unchanged.');

            $bare->__construct(PageReadPolicyEnum::SnapshotOrHostTransaction);
            $afterConstruct = $this->thrownBy(fn() => $bare->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): array => $row));
            self::assertSame($refusal, $afterConstruct::class, $name . ': a first constructor call does not revive it.');
            self::assertSame($consumed, $bare->settlement(), $name);

            // Fixture teardown by the test Host on its own throwaway connection, required by the suite's leak check.
            // It is not derived from the receipt, which grants no rollback or reuse authority, and it is not a consumption example.
            if ($reader->inTransaction()) {
                $reader->rollBack();
            }
        }
    }

    private function field(PdoOneShotPageReadAttempt|PdoPageReadAttempt $attempt, string $key): mixed
    {
        $settlement = $attempt->settlement();
        self::assertNotNull($settlement);

        return $settlement->jsonSerialize()[$key] ?? null;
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
                $class = $frame['class'] ?? null;
                if (! is_string($class) || ! $this->isLibraryClass($class)) {
                    continue;
                }
                if (self::carriesDriver($frame['args'] ?? [])) {
                    $found[] = $class . '::' . $frame['function'];
                }
            }
        }

        return $found;
    }

    /**
     * Every library frame on the chain, so a driver-free result is shown to have
     * inspected the frames that were live at creation.
     *
     * @return list<string>
     */
    private function libraryFrames(Throwable $failure): array
    {
        $found = [];
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            foreach ($current->getTrace() as $frame) {
                $class = $frame['class'] ?? null;
                if (is_string($class) && $this->isLibraryClass($class)) {
                    $found[] = $class . '::' . $frame['function'];
                }
            }
        }

        return $found;
    }

    private function isLibraryClass(string $class): bool
    {
        return str_starts_with($class, 'Maatify\\PhpPersistence\\') && ! str_starts_with($class, 'Maatify\\PhpPersistence\\Tests\\');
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
