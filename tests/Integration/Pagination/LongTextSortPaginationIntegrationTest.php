<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Pagination;

use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum as Direction;
use Maatify\PhpPersistence\Pagination\Repository\PdoPaginator;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;
use Maatify\PhpPersistence\Tests\Support\Pagination\PaginationFixture;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Characterizes how `max_sort_length` truncates long text sort keys and proves
 * the statement-level Host settings documented in the Usage Guide.
 */
final class LongTextSortPaginationIntegrationTest extends PaginationIntegrationTestCase
{
    private const ROWS = 12;
    private const MYSQL_HINT = 'SELECT /*+ SET_VAR(max_sort_length=2048) */';
    private const MARIADB_STATEMENT = 'SET STATEMENT max_sort_length=2048 FOR SELECT';

    /** @return array<string, array{bool}> */
    public static function prepareModes(): array
    {
        return ['native' => [false], 'emulated' => [true]];
    }

    #[DataProvider('prepareModes')]
    public function testStatementSettingRestoresTextOrderThatTheDefaultLimitTruncates(bool $emulated): void
    {
        [$pdo, $table] = $this->connectWithPaginationTable();
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, $emulated);
        // Every value shares more than 1024 bytes of sort weight and differs only after it.
        $fixture = new PaginationFixture($pdo, $table);
        $prefix = str_repeat("\u{337F}", 124);
        $textOrder = [];
        for ($row = 0; $row < self::ROWS; ++$row) {
            $rank = ($row * 5 + 7) % self::ROWS;
            $textOrder[$rank] = $fixture->insertItem(1, 'grid', $prefix . sprintf('%04d', $rank), 0, true, null, '2026-01-01 00:00:00.000000');
        }
        ksort($textOrder);
        $textOrder = array_values($textOrder);
        $idOrder = $textOrder;
        sort($idOrder);
        self::assertNotSame($idOrder, $textOrder);
        self::assertSame((string) self::ROWS, $this->scalar($pdo, "SELECT COUNT(DISTINCT name) FROM `$table`"));
        self::assertSame('1024', $this->scalar($pdo, 'SELECT @@SESSION.max_sort_length'));

        // All keys tie on the truncated prefix, so the numeric tie alone decides:
        // each row appears once, in id order instead of text order.
        self::assertSame($idOrder, $this->pagedIds($pdo, $table, 'SELECT', 'id', Direction::Asc));

        $mysql = self::engine() === 'mysql';
        $select = $mysql ? self::MYSQL_HINT : self::MARIADB_STATEMENT;
        self::assertSame($textOrder, $this->pagedIds($pdo, $table, $select, 'name', Direction::Asc));
        self::assertSame(array_reverse($textOrder), $this->pagedIds($pdo, $table, $select, 'name', Direction::Desc));
        self::assertSame($textOrder, $this->pagedIds($pdo, $table, $select, 'id', Direction::Asc));
        if (! $mysql) {
            // MariaDB accepts the MySQL hint text without applying it.
            self::assertSame($idOrder, $this->pagedIds($pdo, $table, self::MYSQL_HINT, 'id', Direction::Asc));
        }
        self::assertSame('1024', $this->scalar($pdo, 'SELECT @@SESSION.max_sort_length'));
    }

    /**
     * Reads every page through both entry points, which must agree.
     *
     * @return list<int>
     */
    private function pagedIds(PDO $pdo, string $table, string $select, string $tie, Direction $direction): array
    {
        $config = new PaginationConfig(new SortWhitelist(['name' => 'name', 'id' => 'id']), 'name', $direction, $tie, Direction::Asc);
        $count = "SELECT COUNT(*) FROM `$table`";
        $query = new PdoPaginationQueryDescriptor($count, [], $count, [], "$select id FROM `$table`", []);
        $mapper = static fn(array $row): array => ['id' => is_numeric($row['id']) ? (int) $row['id'] : 0];
        $paginator = new PdoPaginator();
        $ids = [];
        for ($page = 1; $page <= 3; ++$page) {
            $request = new PageRequest($page, 4);
            $result = $paginator->paginate($pdo, $query, $request, $config, $mapper);
            $dynamic = $paginator->paginateWithDynamicSort($pdo, $query, $request, $config, [], $mapper);
            self::assertSame($result->data, $dynamic->page->data);
            array_push($ids, ...array_column($result->data, 'id'));
        }

        return $ids;
    }
}
