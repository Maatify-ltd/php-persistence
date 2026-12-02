<?php

declare(strict_types=1);

/**
 * Executes the shipped Host Snapshot B example file, unmodified, against a real database using only a production
 * Composer installation. The example needs application objects, so it cannot run standalone; this fixture is the
 * application. It proves the example's own function: a page is returned and the Host ends the transaction, the
 * source is released idle, and a failure is rethrown unchanged with the source discarded.
 */
use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\HostSnapshotCatalog;
use Maatify\PhpPersistence\Pagination\Criteria\HostSnapshotPagePlan;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\Repository\PdoHostSnapshotSource;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/examples/pagination_host_snapshot_usage.php';

$setting = static function (string $name): string {
    $value = getenv('PHP_PERSISTENCE_IT_' . $name);
    if ($value === false || $value === '') {
        throw new RuntimeException('Missing consumer database setting ' . $name);
    }

    return $value;
};
$dsn = 'mysql:host=' . $setting('HOST') . ';port=' . $setting('PORT') . ';dbname=' . $setting('DATABASE');
$connect = static fn(): PDO => new PDO($dsn, $setting('USER'), $setting('PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$observer = $connect();
$table = 'consumer_b_example_' . bin2hex(random_bytes(6));
$observer->exec("CREATE TABLE $table (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB");
$failure = null;

try {
    $observer->exec("INSERT INTO $table VALUES (1), (2), (3)");
    $config = new PaginationConfig(new SortWhitelist(['id' => 'id']), 'id', SortDirectionEnum::Asc, 'id', SortDirectionEnum::Asc, 10, 1, 50);
    $plan = static fn(string $rows): HostSnapshotPagePlan => new HostSnapshotPagePlan(
        "SELECT COUNT(*) FROM $table",
        "SELECT COUNT(*) FROM $table",
        $rows,
        [],
        [],
        [],
        $config,
        static fn(array $row): array => $row,
    );
    $catalog = new HostSnapshotCatalog(['items' => $plan("SELECT id FROM $table"), 'broken' => $plan('SELECT missing_example_column FROM ' . $table)]);

    // The page is returned, the Host ended the transaction, and the source was released and is still usable.
    $source = PdoHostSnapshotSource::attachExclusive($connect(), $catalog);
    $page = Maatify\PhpPersistence\Examples\readHostSnapshotPage($source, 'items', [], new PageRequest());
    if ($page->total !== 3 || array_column($page->data, 'id') !== [1, 2, 3]) {
        throw new RuntimeException('The example did not return the expected page.');
    }
    $again = Maatify\PhpPersistence\Examples\readHostSnapshotPage($source, 'items', [], new PageRequest());
    if ($again->total !== 3) {
        throw new RuntimeException('The released source was not reusable.');
    }
    $source->retireForHost();

    // A read failure is rethrown unchanged and the example discards the source.
    $broken = PdoHostSnapshotSource::attachExclusive($connect(), $catalog);
    $thrown = null;
    try {
        Maatify\PhpPersistence\Examples\readHostSnapshotPage($broken, 'broken', [], new PageRequest());
    } catch (Throwable $caught) {
        $thrown = $caught;
    }
    if (!$thrown instanceof PDOException || ($thrown->errorInfo[1] ?? null) !== 1054) {
        throw new RuntimeException('The original read failure was not rethrown unchanged.');
    }
    $reused = false;
    try {
        $broken->checkout();
        $reused = true;
    } catch (Throwable) {
        // A discarded source grants nothing.
    }
    if ($reused) {
        throw new RuntimeException('The example left a failed source usable.');
    }
} catch (Throwable $caught) {
    $failure = $caught;

    throw $caught;
} finally {
    unset($source, $again, $broken);
    $observer->exec("DROP TABLE IF EXISTS $table");
}

echo "HOST SNAPSHOT EXAMPLE FILE OK\n";
