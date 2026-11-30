<?php

declare(strict_types=1);

/**
 * Page read attempt against a disposable database: one consistent page on the
 * Host's own PDO, an explicit Host-transaction policy, and failure handling
 * through the receipt. In a Composer project, copy this file and _bootstrap.php
 * to examples/ and run this example there.
 */
use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConsistencyEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadHostActionEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadPolicyEnum;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\Repository\PdoPageReadAttempt;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/_bootstrap.php';

$pdo = php_persistence_example_connect();
$table = php_persistence_example_table_name('page_read');
$pdo->exec("CREATE TABLE `{$table}` (id INT PRIMARY KEY, visible TINYINT NOT NULL) ENGINE=InnoDB");

$exampleFailure = null;
try {
    $pdo->exec("INSERT INTO `{$table}` VALUES (1, 1), (2, 0), (3, 1)");
    $query = new PdoPaginationQueryDescriptor(
        "SELECT COUNT(*) FROM `{$table}`",
        [],
        "SELECT COUNT(*) FROM `{$table}` WHERE visible = :visible",
        ['visible' => 1],
        "SELECT id FROM `{$table}` WHERE visible = :visible",
        ['visible' => 1],
    );
    $config = new PaginationConfig(new SortWhitelist(['id' => 'id']), 'id', SortDirectionEnum::Asc, 'id', SortDirectionEnum::Asc);
    $mapper = static fn(array $row): array => ['id' => php_persistence_example_to_int($row['id'])];

    // Simple use: the Host's idle PDO, no transaction SQL in the application.
    $page = (new PdoPageReadAttempt())->run($pdo, $query, new PageRequest(), $config, $mapper);
    php_persistence_example_assert($page->total === 3 && $page->filtered === 2 && $page->data === [['id' => 1], ['id' => 3]], 'unexpected page');
    php_persistence_example_assert(! $pdo->inTransaction(), 'the owned read is finished');

    // Inside its own transaction, the Host selects the Host-managed policy explicitly.
    $pdo->beginTransaction();
    $hostRead = new PdoPageReadAttempt(PageReadPolicyEnum::SnapshotOrHostTransaction);
    $hostRead->run($pdo, $query, new PageRequest(), $config, $mapper);
    php_persistence_example_assert($hostRead->settlement()?->consistency === PageReadConsistencyEnum::HostDefined, 'the Host transaction defines consistency');
    php_persistence_example_assert($pdo->inTransaction(), 'the Host transaction is untouched');
    $pdo->commit();

    // A failure keeps its original exception. Keep the attempt to read the receipt and apply its Host action.
    $failingRead = new PdoPageReadAttempt();
    $mapperFailure = new RuntimeException('Example mapper failure.');
    try {
        $failingRead->run($pdo, $query, new PageRequest(), $config, static fn(array $row): never => throw $mapperFailure);
    } catch (RuntimeException $failure) {
        php_persistence_example_assert($failure === $mapperFailure, 'the mapper failure keeps its identity');
        $action = $failingRead->settlement()?->hostAction;
        if ($action !== PageReadHostActionEnum::None) {
            // ResolveHostScope or StopAndReconcileConnection: stop using this PDO and
            // reconcile or retire it. The package never retries, closes or replaces it.
            throw new RuntimeException('This example expects a confirmed rollback after a mapper failure.');
        }
    }
    php_persistence_example_assert(! $pdo->inTransaction(), 'the rolled-back read leaves the session idle');
} catch (Throwable $caught) {
    $exampleFailure = $caught;

    throw $caught;
} finally {
    try {
        $pdo->exec("DROP TABLE IF EXISTS `{$table}`");
    } catch (Throwable $cleanupFailure) {
        if ($exampleFailure === null) {
            throw $cleanupFailure;
        }
    }
}

echo "PAGE READ ATTEMPT OK\n";
