<?php

declare(strict_types=1);

/**
 * Executes the shipped Host Snapshot B example file, unmodified, against a real database using only a production
 * Composer installation. The example needs application objects, so it cannot run standalone; this fixture is the
 * application. It proves the example's own function: a page is returned and the Host ends the transaction, the
 * source is released idle and retires with the confirmed disposition, and a failure is rethrown as the exact same
 * object with the source discarded.
 */
use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\HostSnapshotCatalog;
use Maatify\PhpPersistence\Pagination\Criteria\HostSnapshotPagePlan;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Enum\HostSnapshotRetirementDispositionEnum;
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
    // A Throwable created before the call: the example must rethrow this exact object, not a copy or a wrapper.
    $mapperFailure = new LogicException('mapper failure raised by the Host');
    $plan = static fn(string $rows, Closure $mapper): HostSnapshotPagePlan => new HostSnapshotPagePlan(
        "SELECT COUNT(*) FROM $table",
        "SELECT COUNT(*) FROM $table",
        $rows,
        [],
        [],
        [],
        $config,
        $mapper,
    );
    $catalog = new HostSnapshotCatalog([
        'items' => $plan("SELECT id FROM $table", static fn(array $row): array => $row),
        'mapper' => $plan("SELECT id FROM $table", static fn(array $row): never => throw $mapperFailure),
        'broken' => $plan('SELECT missing_example_column FROM ' . $table, static fn(array $row): array => $row),
    ]);

    // Success: the page is returned, the Host ended the transaction, the source was released idle and is reusable,
    // and retiring it hands the original PDO back idle with the confirmed disposition.
    $source = PdoHostSnapshotSource::attachExclusive($connect(), $catalog);
    $page = Maatify\PhpPersistence\Examples\readHostSnapshotPage($source, 'items', [], new PageRequest());
    if ($page->total !== 3 || array_column($page->data, 'id') !== [1, 2, 3]) {
        throw new RuntimeException('The example did not return the expected page.');
    }
    $again = Maatify\PhpPersistence\Examples\readHostSnapshotPage($source, 'items', [], new PageRequest());
    if ($again->total !== 3) {
        throw new RuntimeException('The released source was not reusable.');
    }
    $retired = $source->retireForHost();
    if ($retired->disposition !== HostSnapshotRetirementDispositionEnum::ReturnedIdle || $retired->pdo->inTransaction()) {
        throw new RuntimeException('The example did not leave the source idle and returnable.');
    }

    // A mapper failure: the example rethrows the same object and discards the source, which then refuses new work.
    $failing = PdoHostSnapshotSource::attachExclusive($connect(), $catalog);
    $thrown = null;
    try {
        Maatify\PhpPersistence\Examples\readHostSnapshotPage($failing, 'mapper', [], new PageRequest());
    } catch (Throwable $caught) {
        $thrown = $caught;
    }
    if ($thrown !== $mapperFailure) {
        throw new RuntimeException('The example did not rethrow the exact mapper failure.');
    }
    $refused = false;
    try {
        $failing->checkout();
    } catch (Throwable) {
        $refused = true;
    }
    if (!$refused) {
        throw new RuntimeException('The example left a failed source usable.');
    }

    // A driver failure keeps its own evidence as well.
    $broken = PdoHostSnapshotSource::attachExclusive($connect(), $catalog);
    $driverFailure = null;
    try {
        Maatify\PhpPersistence\Examples\readHostSnapshotPage($broken, 'broken', [], new PageRequest());
    } catch (Throwable $caught) {
        $driverFailure = $caught;
    }
    if (!$driverFailure instanceof PDOException || ($driverFailure->errorInfo[1] ?? null) !== 1054) {
        throw new RuntimeException('The driver failure was not rethrown with its own diagnostics.');
    }
} catch (Throwable $caught) {
    $failure = $caught;

    throw $caught;
} finally {
    unset($source, $again, $retired, $failing, $broken);
    // A cleanup failure never replaces the first failure, and without one it fails the scenario.
    try {
        if ($observer->exec("DROP TABLE IF EXISTS $table") === false) {
            throw new RuntimeException('The fixture table drop was not acknowledged.');
        }
    } catch (Throwable $cleanupFailure) {
        if ($failure === null) {
            throw $cleanupFailure;
        }
        fwrite(STDERR, 'Fixture cleanup failed: ' . $cleanupFailure->getMessage() . "\n");
    }
}

echo "HOST SNAPSHOT EXAMPLE FILE OK\n";
