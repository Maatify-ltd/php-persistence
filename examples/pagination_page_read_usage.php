<?php

declare(strict_types=1);

/**
 * Page read attempt against a disposable database. Unreleased: this capability
 * is in the current source candidate, not in the tagged 1.0.0 release.
 *
 * It shows one consistent page on the Host's own PDO, the explicit
 * Host-transaction policy, and failure handling through the receipt. Every
 * attempt is kept so its receipt can be read. After a failure the Host applies
 * the receipt's Host action before any further SQL on the same PDO and
 * rethrows the original failure unchanged; nothing is retried. Fixture setup
 * and cleanup use a separate connection, and cleanup runs only after the Host
 * session is resolved or retired. In a Composer project, copy this file and
 * _bootstrap.php to examples/ and run this example there.
 */
use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConsistencyEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadHostActionEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadPolicyEnum;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\Repository\PdoPageReadAttempt;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/_bootstrap.php';

/**
 * The Host's connection as an application would hold it. A retired connection
 * is never used again.
 *
 * @return array{pdo: ?PDO, session: int}
 */
function php_persistence_example_host(PDO $pdo): array
{
    $statement = $pdo->query('SELECT CONNECTION_ID()');
    if ($statement === false) {
        throw new RuntimeException('Could not identify the Host session.');
    }

    return ['pdo' => $pdo, 'session' => php_persistence_example_to_int($statement->fetchColumn())];
}

/** @param array{pdo: ?PDO, session: int} $host */
function php_persistence_example_host_pdo(array $host): PDO
{
    return $host['pdo'] ?? throw new LogicException('A retired Host connection is never reused.');
}

/**
 * Stops all use of the Host PDO. No SQL is sent on it; the Host ends the
 * server session from its separate administration connection.
 *
 * @param array{pdo: ?PDO, session: int} $host
 */
function php_persistence_example_retire(array &$host, PDO $admin): void
{
    $host['pdo'] = null;
    try {
        $admin->exec('KILL CONNECTION ' . $host['session']);
    } catch (PDOException $alreadyGone) {
        // 1094: the server session had already ended.
        if (($alreadyGone->errorInfo[1] ?? null) !== 1094) {
            throw $alreadyGone;
        }
    }
}

/**
 * Runs one attempt on the Host connection. On failure it applies the receipt's
 * Host action before any further SQL on that PDO, then rethrows the original
 * failure unchanged. It never retries and never falls back to another path.
 *
 * @template TItem of array<array-key, mixed>|object
 * @param array{pdo: ?PDO, session: int} $host
 * @param callable(array<string, mixed>): TItem $mapper
 * @param Closure(): void $resolveHostScope The Host's own resolution of its scope on the same session.
 * @return PageResultDTO<TItem>
 */
function php_persistence_example_read_page(
    PdoPageReadAttempt $attempt,
    array &$host,
    PDO $admin,
    PdoPaginationQueryDescriptor $query,
    PaginationConfig $config,
    callable $mapper,
    Closure $resolveHostScope,
): PageResultDTO {
    try {
        return $attempt->run(php_persistence_example_host_pdo($host), $query, new PageRequest(), $config, $mapper);
    } catch (Throwable $failure) {
        match ($attempt->settlement()?->hostAction) {
            // The attempt settled its own work; the session may continue.
            PageReadHostActionEnum::None => null,
            // The same session was observed; the Host resolves its own scope before anything else.
            PageReadHostActionEnum::ResolveHostScope => $resolveHostScope(),
            // STOP_AND_RECONCILE_CONNECTION, or no receipt: no further SQL on this PDO.
            default => php_persistence_example_retire($host, $admin),
        };

        throw $failure;
    }
}

$admin = php_persistence_example_connect();
$table = php_persistence_example_table_name('page_read');
$admin->exec("CREATE TABLE `{$table}` (id INT PRIMARY KEY, visible TINYINT NOT NULL) ENGINE=InnoDB");
$host = ['pdo' => null, 'session' => 0];

$exampleFailure = null;
try {
    $admin->exec("INSERT INTO `{$table}` VALUES (1, 1), (2, 0), (3, 1)");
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
    $noHostScope = static fn() => throw new LogicException('No Host scope is open here.');
    $host = php_persistence_example_host(php_persistence_example_connect());
    $rollBackHostScope = static function () use (&$host): void {
        php_persistence_example_host_pdo($host)->rollBack();
    };

    // Simple use: the Host's idle PDO, no transaction SQL in the application.
    $read = new PdoPageReadAttempt();
    $page = php_persistence_example_read_page($read, $host, $admin, $query, $config, $mapper, $noHostScope);
    php_persistence_example_assert($page->total === 3 && $page->filtered === 2 && $page->data === [['id' => 1], ['id' => 3]], 'unexpected page');
    php_persistence_example_assert($read->settlement()?->consistency === PageReadConsistencyEnum::SingleSnapshot, 'one owned snapshot');
    php_persistence_example_assert(! php_persistence_example_host_pdo($host)->inTransaction(), 'the owned read is finished');

    // Inside its own transaction, the Host selects the Host-managed policy explicitly.
    php_persistence_example_host_pdo($host)->beginTransaction();
    $hostRead = new PdoPageReadAttempt(PageReadPolicyEnum::SnapshotOrHostTransaction);
    php_persistence_example_read_page($hostRead, $host, $admin, $query, $config, $mapper, $rollBackHostScope);
    php_persistence_example_assert($hostRead->settlement()?->consistency === PageReadConsistencyEnum::HostDefined, 'the Host transaction defines consistency');
    php_persistence_example_assert(php_persistence_example_host_pdo($host)->inTransaction(), 'the Host transaction is untouched');
    php_persistence_example_host_pdo($host)->commit();

    // Owned read, mapper failure: the attempt rolls back and confirms the idle session (action NONE).
    $mapperFailure = new RuntimeException('Example mapper failure.');
    $failingMapper = static fn(array $row): never => throw $mapperFailure;
    $ownedFailure = new PdoPageReadAttempt();
    try {
        php_persistence_example_read_page($ownedFailure, $host, $admin, $query, $config, $failingMapper, $noHostScope);
    } catch (RuntimeException $failure) {
        php_persistence_example_assert($failure === $mapperFailure, 'the mapper failure keeps its identity');
    }
    php_persistence_example_assert($ownedFailure->settlement()?->hostAction === PageReadHostActionEnum::None, 'a confirmed rollback needs no Host action');
    php_persistence_example_assert(! php_persistence_example_host_pdo($host)->inTransaction(), 'the rolled-back read leaves the session idle');

    // Host-managed read, mapper failure: the same session was observed, so the Host resolves its own scope.
    php_persistence_example_host_pdo($host)->beginTransaction();
    $hostFailure = new PdoPageReadAttempt(PageReadPolicyEnum::SnapshotOrHostTransaction);
    try {
        php_persistence_example_read_page($hostFailure, $host, $admin, $query, $config, $failingMapper, $rollBackHostScope);
    } catch (RuntimeException $failure) {
        php_persistence_example_assert($failure === $mapperFailure, 'the mapper failure keeps its identity');
    }
    php_persistence_example_assert($hostFailure->settlement()?->hostAction === PageReadHostActionEnum::ResolveHostScope, 'the Host resolves its own scope');
    php_persistence_example_assert($host['pdo'] !== null && ! php_persistence_example_host_pdo($host)->inTransaction(), 'the Host rolled back its own transaction');

    // The Host session is lost while the page is read: the attempt cannot confirm it and the Host retires the PDO.
    $lostSession = $host['session'];
    $lost = false;
    $lostRead = new PdoPageReadAttempt();
    try {
        php_persistence_example_read_page($lostRead, $host, $admin, $query, $config, static function (array $row) use ($admin, $lostSession, $mapper, &$lost): array {
            // Simulates a connection loss from outside; the mapper never uses the Host PDO.
            if (! $lost) {
                $lost = $admin->exec('KILL CONNECTION ' . $lostSession) !== false;
            }

            return $mapper($row);
        }, $noHostScope);
        throw new LogicException('A lost session never returns a page.');
    } catch (PDOException) {
        // The Host's own driver failure, rethrown unchanged after the PDO was retired.
        php_persistence_example_assert($lostRead->settlement()?->hostAction === PageReadHostActionEnum::StopAndReconcileConnection, 'an unconfirmed session must be stopped');
    }
    php_persistence_example_assert($host['pdo'] === null, 'the Host stopped using the PDO');
    // Further work uses a new Host connection.
    $host = php_persistence_example_host(php_persistence_example_connect());
    php_persistence_example_read_page(new PdoPageReadAttempt(), $host, $admin, $query, $config, $mapper, $noHostScope);
} catch (Throwable $caught) {
    $exampleFailure = $caught;

    throw $caught;
} finally {
    try {
        // Cleanup runs only on the separate connection, after the Host session is resolved or retired.
        if ($host['pdo'] !== null && ($exampleFailure !== null || $host['pdo']->inTransaction())) {
            php_persistence_example_retire($host, $admin);
        }
        $admin->exec("DROP TABLE IF EXISTS `{$table}`");
    } catch (Throwable $cleanupFailure) {
        if ($exampleFailure === null) {
            throw $cleanupFailure;
        }
    }
}

echo "PAGE READ ATTEMPT OK\n";
