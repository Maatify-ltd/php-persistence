<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Pagination;

use LogicException;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Enum\PageReadPolicyEnum;
use Maatify\PhpPersistence\Pagination\Exception\InvalidPaginationQueryException;
use Maatify\PhpPersistence\Pagination\Exception\PaginationLifecycleException;
use Maatify\PhpPersistence\Pagination\Repository\PdoOneShotPageReadAttempt;
use Maatify\PhpPersistence\Pagination\Repository\PdoPageReadAttempt;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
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
    public function testOwnedReadReturnsThePageAndCommitsOnce(string $class, string $refusal): void
    {
        [$reader, $table] = $this->connectWithPaginationTable();
        $this->insertMultiTenantDataset($reader, $table);
        $attempt = new $class();

        self::assertNull($attempt->settlement());
        $page = $attempt->run($reader, $this->descriptor($table), new PageRequest(1, 10, 'id', 'ASC'), $this->config(), static fn(array $row): array => $row);

        self::assertSame([4, 3, 3], [$page->total, $page->filtered, count($page->data)]);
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
            $page = $attempt->run($reader, $this->descriptor($table), new PageRequest(1, 10, 'id', 'ASC'), $this->config(), static fn(array $row): array => $row);
            self::assertTrue($reader->inTransaction(), 'The Host scope is left to the Host.');
            $reader->rollBack();
            self::assertSame('HOST_MANAGED', $this->field($attempt, 'scope'));
            self::assertSame('NOT_OWNED', $this->field($attempt, 'transactionOutcome'));
            $observed[] = [[$page->total, $page->filtered, count($page->data)], $attempt->settlement()?->jsonSerialize()];
        }

        self::assertSame($observed[0], $observed[1]);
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
     * The mapper failure keeps its identity and first-error precedence, the owned
     * transaction is rolled back, and a refusal-typed external Throwable is not
     * re-typed or replaced.
     *
     * @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class
     * @param class-string<Throwable> $refusal
     */
    #[DataProvider('facades')]
    public function testMapperFailureKeepsIdentityEvenWhenItHasTheRefusalType(string $class, string $refusal): void
    {
        foreach ([new RuntimeException('mapper rejected the row'), new $refusal('external, same type as the refusal')] as $primary) {
            [$reader, $table] = $this->connectWithPaginationTable();
            $this->insertMultiTenantDataset($reader, $table);
            $attempt = new $class();

            $failure = $this->thrownBy(fn() => $attempt->run($reader, $this->descriptor($table), new PageRequest(), $this->config(), static fn(array $row): never => throw $primary));

            self::assertSame($primary, $failure);
            self::assertSame([], $this->driverFrames($failure));
            self::assertSame('READ', $this->field($attempt, 'failureStage'));
            self::assertSame('ROLLED_BACK', $this->field($attempt, 'transactionOutcome'));
            self::assertSame('IDLE_OBSERVED', $this->field($attempt, 'connectionObservation'));
            self::assertFalse($reader->inTransaction());
        }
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
        self::assertSame([], $this->driverFrames($reentry));
        self::assertSame([], $this->driverFrames($repeat));
        self::assertSame(3, $page->filtered);
        self::assertSame($receipt, $attempt->settlement(), 'A refused call never overwrites the terminal receipt.');
        self::assertSame('OWNED', $this->field($attempt, 'scope'));
        self::assertFalse($other->inTransaction(), 'The refused reentry used the other PDO for nothing.');
        self::assertFalse($reader->inTransaction());
    }

    private function field(PdoOneShotPageReadAttempt|PdoPageReadAttempt $attempt, string $key): mixed
    {
        $settlement = $attempt->settlement();
        self::assertNotNull($settlement);

        return $settlement->jsonSerialize()[$key] ?? null;
    }

    /** @return list<string> */
    private function driverFrames(Throwable $failure): array
    {
        $found = [];
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            foreach ($current->getTrace() as $frame) {
                $class = $frame['class'] ?? null;
                if (! is_string($class) || ! str_starts_with($class, 'Maatify\\PhpPersistence\\') || str_starts_with($class, 'Maatify\\PhpPersistence\\Tests\\')) {
                    continue;
                }
                foreach ($frame['args'] ?? [] as $argument) {
                    $value = $argument instanceof SensitiveParameterValue ? $argument->getValue() : $argument;
                    if ($value instanceof PDO || $value instanceof PDOStatement) {
                        $found[] = $class . '::' . $frame['function'];
                    }
                }
            }
        }

        return $found;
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
