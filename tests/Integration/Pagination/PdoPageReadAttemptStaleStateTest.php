<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Pagination;

use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\Enum\PageReadPolicyEnum;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException;
use Maatify\PhpPersistence\Pagination\Repository\PdoPageReadAttempt;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;
use Maatify\PhpPersistence\Tests\Integration\Transaction\DeadlockIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * A genuine deadlock leaves PDO reporting the victim's ended transaction as
 * active. The page read preflight refreshes that state; the disagreement is
 * refused under both policies instead of being taken as an idle admission.
 */
final class PdoPageReadAttemptStaleStateTest extends DeadlockIntegrationTestCase
{
    /** @return iterable<string, array{PageReadPolicyEnum}> */
    public static function policies(): iterable
    {
        yield 'strict' => [PageReadPolicyEnum::SnapshotRequired];
        yield 'opt-in' => [PageReadPolicyEnum::SnapshotOrHostTransaction];
    }

    #[DataProvider('policies')]
    public function testRefreshedTransactionStateIsNotAnIdleAdmission(PageReadPolicyEnum $policy): void
    {
        $victim = $this->connect();
        self::assertTrue($victim->beginTransaction());
        $this->provokeDeadlockAsVictim($victim);
        self::assertTrue($victim->inTransaction(), 'Precondition: PDO still reports the rolled-back transaction.');
        $table = $this->deadlockFixtureTable();
        $attempt = new PdoPageReadAttempt($policy);

        $failure = null;
        try {
            $attempt->run(
                $victim,
                new PdoPaginationQueryDescriptor("SELECT COUNT(*) FROM `$table`", [], "SELECT COUNT(*) FROM `$table`", [], "SELECT id, payload FROM `$table`", []),
                new PageRequest(),
                new PaginationConfig(new SortWhitelist(['id' => 'id']), 'id', SortDirectionEnum::Asc, 'id', SortDirectionEnum::Asc),
                static fn(array $row): array => $row,
            );
        } catch (Throwable $caught) {
            $failure = $caught;
        }

        self::assertInstanceOf(PaginationExecutionException::class, $failure);
        $settlement = $attempt->settlement();
        self::assertNotNull($settlement);
        self::assertSame([
            'scope' => 'NOT_ADMITTED',
            'consistency' => 'NOT_ESTABLISHED',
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
        ], $settlement->jsonSerialize());
        self::assertFalse($victim->inTransaction());
    }
}
