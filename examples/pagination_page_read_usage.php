<?php

declare(strict_types=1);

/**
 * Page read attempt against a disposable database. The capability was added in
 * 1.1.0 and is not in the 1.0.0 release. This example uses
 * `PdoOneShotPageReadAttempt`, which is Unreleased candidate-only code and is
 * absent from the tagged 1.1.0 example, which uses `PdoPageReadAttempt`. The
 * deprecated `PdoPageReadAttempt` has the same behavior but refuses a
 * repeated or reentrant call with a native `LogicException`. Do not copy this
 * example against a tagged 1.1.0 install; use the class name of that release.
 *
 * It shows one consistent page on the Host's own PDO, the explicit
 * Host-transaction policy, and failure handling through the receipt. Every
 * attempt is kept so its receipt can be read. After a failure the Host applies
 * the receipt's Host action before any further SQL on the same PDO and
 * rethrows the original failure unchanged, whatever happens during recovery;
 * nothing is retried. A failed or unacknowledged recovery stops all use of the
 * PDO at once. Fixture setup and cleanup use a separate connection, and the
 * fixture table is dropped only when no Host session is left unresolved;
 * otherwise it is left to the disposable database's lifecycle cleanup.
 * In a Composer project, copy this file and _bootstrap.php to examples/ and
 * run this example there.
 */
use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConsistencyEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadHostActionEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadPolicyEnum;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\Repository\PdoOneShotPageReadAttempt;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/_bootstrap.php';

/**
 * The Host's connection as an application would hold it. The recovery state
 * is kept apart from the PDO reference: `usable` may run SQL, `unresolved`
 * was stopped without proof that its server session ended, and `retired` was
 * stopped with that proof (or never opened).
 *
 * @return array{pdo: ?PDO, session: int, state: 'usable'|'unresolved'|'retired'}
 */
function php_persistence_example_host(PDO $pdo): array
{
    $statement = $pdo->query('SELECT CONNECTION_ID()');
    if ($statement === false) {
        throw new RuntimeException('Could not identify the Host session.');
    }

    return ['pdo' => $pdo, 'session' => php_persistence_example_to_int($statement->fetchColumn()), 'state' => 'usable'];
}

/** @param array{pdo: ?PDO, session: int, state: 'usable'|'unresolved'|'retired'} $host */
function php_persistence_example_host_pdo(array $host): PDO
{
    if ($host['state'] !== 'usable' || $host['pdo'] === null) {
        throw new LogicException('A stopped Host connection is never used again.');
    }

    return $host['pdo'];
}

/**
 * Stops all use of the Host PDO first, then asks for its server session to
 * end. The state becomes `retired` only when that end is confirmed; otherwise
 * it stays `unresolved`. Never throws: a failure is returned as secondary
 * evidence so it cannot replace the original failure.
 *
 * @param array{pdo: ?PDO, session: int, state: 'usable'|'unresolved'|'retired'} $host
 * @param Closure(int): void $endSession Ends the server session from another connection and returns only after its absence is confirmed; throws otherwise.
 * @return list<Throwable>
 */
function php_persistence_example_retire(array &$host, Closure $endSession): array
{
    $host['pdo'] = null;
    $host['state'] = 'unresolved';
    try {
        $endSession($host['session']);
    } catch (Throwable $notConfirmed) {
        return [$notConfirmed];
    }
    $host['state'] = 'retired';

    return [];
}

/**
 * Applies the receipt's Host action. Never throws. NONE means the attempt
 * needs no extra action; it is not a certificate for unlimited reuse.
 * RESOLVE_HOST_SCOPE runs the Host's own resolution, which must acknowledge
 * success; otherwise the connection is stopped. STOP_AND_RECONCILE_CONNECTION,
 * or a missing receipt, stops the connection without any further SQL on it.
 *
 * @param array{pdo: ?PDO, session: int, state: 'usable'|'unresolved'|'retired'} $host
 * @param Closure(PDO): bool $resolveHostScope Resolves the Host's own scope on the same session and returns its acknowledgement.
 * @param Closure(int): void $endSession
 * @return list<Throwable> Secondary recovery evidence, never the original failure.
 */
function php_persistence_example_apply_host_action(
    ?PageReadHostActionEnum $action,
    array &$host,
    Closure $resolveHostScope,
    Closure $endSession,
): array {
    if ($action === PageReadHostActionEnum::None) {
        return [];
    }
    if ($action === PageReadHostActionEnum::ResolveHostScope) {
        try {
            if ($resolveHostScope(php_persistence_example_host_pdo($host)) === true) {
                return [];
            }
            $secondary = [new RuntimeException('The Host scope resolution was not acknowledged.')];
        } catch (Throwable $resolutionFailure) {
            $secondary = [$resolutionFailure];
        }

        return [...$secondary, ...php_persistence_example_retire($host, $endSession)];
    }

    return php_persistence_example_retire($host, $endSession);
}

/**
 * Runs one attempt on the Host connection. On failure it applies the receipt's
 * Host action before any further SQL on that PDO, records any recovery
 * failure in $secondary, and rethrows the original failure unchanged.
 *
 * @template TItem of array<array-key, mixed>|object
 * @param array{pdo: ?PDO, session: int, state: 'usable'|'unresolved'|'retired'} $host
 * @param callable(array<string, mixed>): TItem $mapper
 * @param Closure(PDO): bool $resolveHostScope
 * @param Closure(int): void $endSession
 * @param list<Throwable> $secondary
 * @return PageResultDTO<TItem>
 */
function php_persistence_example_read_page(
    PdoOneShotPageReadAttempt $attempt,
    array &$host,
    PdoPaginationQueryDescriptor $query,
    PaginationConfig $config,
    callable $mapper,
    Closure $resolveHostScope,
    Closure $endSession,
    array &$secondary,
): PageResultDTO {
    try {
        return $attempt->run(php_persistence_example_host_pdo($host), $query, new PageRequest(), $config, $mapper);
    } catch (Throwable $failure) {
        php_persistence_example_fail_after_host_action($failure, $attempt->settlement()?->hostAction, $host, $resolveHostScope, $endSession, $secondary);
    }
}

/**
 * Applies the Host action for a failed attempt, records any recovery failure
 * in $secondary, and always rethrows the original failure itself.
 *
 * @param array{pdo: ?PDO, session: int, state: 'usable'|'unresolved'|'retired'} $host
 * @param Closure(PDO): bool $resolveHostScope
 * @param Closure(int): void $endSession
 * @param list<Throwable> $secondary
 */
function php_persistence_example_fail_after_host_action(
    Throwable $failure,
    ?PageReadHostActionEnum $action,
    array &$host,
    Closure $resolveHostScope,
    Closure $endSession,
    array &$secondary,
): never {
    $secondary = [...$secondary, ...php_persistence_example_apply_host_action($action, $host, $resolveHostScope, $endSession)];

    throw $failure;
}

/**
 * Fixture cleanup on the separate connection. A usable Host connection that
 * may still hold a scope is stopped first. The fixture is dropped only when
 * no Host session is unresolved. With an original failure in flight, cleanup
 * failures are only recorded; without one, they propagate.
 *
 * @param array{pdo: ?PDO, session: int, state: 'usable'|'unresolved'|'retired'} $host
 * @param Closure(int): void $endSession
 * @param Closure(): void $drop
 * @param list<Throwable> $secondary
 * @return bool Whether the fixture was dropped.
 */
function php_persistence_example_cleanup(array &$host, Closure $endSession, Closure $drop, ?Throwable $primary, array &$secondary): bool
{
    if ($host['state'] === 'usable' && ($primary !== null || $host['pdo']?->inTransaction() !== false)) {
        $secondary = [...$secondary, ...php_persistence_example_retire($host, $endSession)];
    }
    if ($host['state'] === 'unresolved') {
        if ($primary === null && $secondary !== []) {
            throw $secondary[0];
        }

        return false;
    }
    try {
        $drop();
    } catch (Throwable $dropFailure) {
        if ($primary === null) {
            throw $dropFailure;
        }
        $secondary[] = $dropFailure;

        return false;
    }

    return true;
}

/**
 * Fixture-only end of a stopped Host session, from the separate fixture
 * connection. An acknowledged KILL is only a request: the server returns
 * before the session is gone. This returns normally only after a bounded
 * observation confirms the session is absent; otherwise it throws, so the
 * session stays unresolved and the fixture is not dropped. KILL is sent once
 * and never retried, and nothing is sent on the stopped PDO. This says nothing
 * about the engine's transaction outcome and certifies no connection reuse.
 *
 * @param Closure(int): (int|false) $kill Sends KILL CONNECTION for the session.
 * @param Closure(int): bool $isPresent Whether the session is still listed.
 * @param (Closure(): float)|null $now Monotonic seconds.
 * @param (Closure(): void)|null $pause Waits briefly between observations.
 */
function php_persistence_example_end_session(
    int $session,
    Closure $kill,
    Closure $isPresent,
    float $deadlineSeconds,
    ?Closure $now = null,
    ?Closure $pause = null,
): void {
    $now ??= static fn(): float => hrtime(true) / 1e9;
    $pause ??= static function (): void {
        usleep(50_000);
    };
    try {
        if ($kill($session) === false) {
            throw new RuntimeException('The fixture KILL was not acknowledged.');
        }
    } catch (PDOException $request) {
        // 1094: no such thread. The absence is still confirmed below.
        if (($request->errorInfo[1] ?? null) !== 1094) {
            throw $request;
        }
    }
    $deadline = $now() + $deadlineSeconds;
    while ($isPresent($session)) {
        if ($now() >= $deadline) {
            throw new RuntimeException('The stopped Host session was still present at the deadline.');
        }
        $pause();
    }
}

$exampleScript = $_SERVER['SCRIPT_FILENAME'] ?? null;
if (! is_string($exampleScript) || realpath($exampleScript) !== __FILE__) {
    // Loaded only for the helper functions above, for example by a test.
    return;
}

$admin = php_persistence_example_connect();
// Fixture-only way to end a stopped Host session; it is not part of the package API.
$endSession = static function (int $session) use ($admin): void {
    php_persistence_example_end_session(
        $session,
        static fn(int $id): int|false => $admin->exec('KILL CONNECTION ' . $id),
        static function (int $id) use ($admin): bool {
            // The fixture account sees its own sessions; a killed session stays listed until the server removes it.
            $statement = $admin->query('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ' . $id);
            if ($statement === false) {
                throw new RuntimeException('Could not observe the stopped Host session.');
            }

            return php_persistence_example_to_int($statement->fetchColumn()) > 0;
        },
        5.0,
    );
};
$table = php_persistence_example_table_name('page_read');
$admin->exec("CREATE TABLE `{$table}` (id INT PRIMARY KEY, visible TINYINT NOT NULL) ENGINE=InnoDB");
// No Host session is open yet.
$host = ['pdo' => null, 'session' => 0, 'state' => 'retired'];
/** @var list<Throwable> $secondary */
$secondary = [];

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
    $noHostScope = static fn(PDO $pdo): bool => false;
    $rollBackHostScope = static fn(PDO $pdo): bool => $pdo->rollBack();
    $host = php_persistence_example_host(php_persistence_example_connect());

    // Simple use: the Host's idle PDO, no transaction SQL in the application.
    $read = new PdoOneShotPageReadAttempt();
    $page = php_persistence_example_read_page($read, $host, $query, $config, $mapper, $noHostScope, $endSession, $secondary);
    php_persistence_example_assert($page->total === 3 && $page->filtered === 2 && $page->data === [['id' => 1], ['id' => 3]], 'unexpected page');
    php_persistence_example_assert($read->settlement()?->consistency === PageReadConsistencyEnum::SingleSnapshot, 'one owned snapshot');
    php_persistence_example_assert(! php_persistence_example_host_pdo($host)->inTransaction(), 'the owned read is finished');

    // Inside its own transaction, the Host selects the Host-managed policy explicitly.
    php_persistence_example_host_pdo($host)->beginTransaction();
    $hostRead = new PdoOneShotPageReadAttempt(PageReadPolicyEnum::SnapshotOrHostTransaction);
    php_persistence_example_read_page($hostRead, $host, $query, $config, $mapper, $rollBackHostScope, $endSession, $secondary);
    php_persistence_example_assert($hostRead->settlement()?->consistency === PageReadConsistencyEnum::HostDefined, 'the Host transaction defines consistency');
    php_persistence_example_assert(php_persistence_example_host_pdo($host)->inTransaction(), 'the Host transaction is untouched');
    php_persistence_example_host_pdo($host)->commit();

    // Owned read, mapper failure: the attempt rolls back and confirms the idle session (action NONE).
    $mapperFailure = new RuntimeException('Example mapper failure.');
    $failingMapper = static fn(array $row): never => throw $mapperFailure;
    $ownedFailure = new PdoOneShotPageReadAttempt();
    try {
        php_persistence_example_read_page($ownedFailure, $host, $query, $config, $failingMapper, $noHostScope, $endSession, $secondary);
    } catch (RuntimeException $failure) {
        php_persistence_example_assert($failure === $mapperFailure, 'the mapper failure keeps its identity');
    }
    php_persistence_example_assert($ownedFailure->settlement()?->hostAction === PageReadHostActionEnum::None, 'a confirmed rollback needs no Host action');
    php_persistence_example_assert(! php_persistence_example_host_pdo($host)->inTransaction(), 'the rolled-back read leaves the session idle');

    // Host-managed read, mapper failure: the same session was observed, so the Host resolves its own scope.
    php_persistence_example_host_pdo($host)->beginTransaction();
    $hostFailure = new PdoOneShotPageReadAttempt(PageReadPolicyEnum::SnapshotOrHostTransaction);
    try {
        php_persistence_example_read_page($hostFailure, $host, $query, $config, $failingMapper, $rollBackHostScope, $endSession, $secondary);
    } catch (RuntimeException $failure) {
        php_persistence_example_assert($failure === $mapperFailure, 'the mapper failure keeps its identity');
    }
    php_persistence_example_assert($hostFailure->settlement()?->hostAction === PageReadHostActionEnum::ResolveHostScope, 'the Host resolves its own scope');
    php_persistence_example_assert($host['state'] === 'usable' && ! php_persistence_example_host_pdo($host)->inTransaction(), 'the Host rolled back its own transaction');

    // The Host session is lost while the page is read: the attempt cannot confirm it and the Host stops the PDO.
    $lostSession = $host['session'];
    $lost = false;
    $lostRead = new PdoOneShotPageReadAttempt();
    try {
        php_persistence_example_read_page($lostRead, $host, $query, $config, static function (array $row) use ($admin, $lostSession, $mapper, &$lost): array {
            // Simulates a connection loss from outside; the mapper never uses the Host PDO.
            if (! $lost) {
                $lost = $admin->exec('KILL CONNECTION ' . $lostSession) !== false;
            }

            return $mapper($row);
        }, $noHostScope, $endSession, $secondary);
        throw new LogicException('A lost session never returns a page.');
    } catch (PDOException) {
        // The Host's own driver failure, rethrown unchanged after the PDO was stopped.
        php_persistence_example_assert($lostRead->settlement()?->hostAction === PageReadHostActionEnum::StopAndReconcileConnection, 'an unconfirmed session must be stopped');
    }
    php_persistence_example_assert($host['state'] === 'retired' && $host['pdo'] === null, 'the Host stopped the PDO and confirmed its session ended');
    // Further work uses a new Host connection.
    $host = php_persistence_example_host(php_persistence_example_connect());
    php_persistence_example_read_page(new PdoOneShotPageReadAttempt(), $host, $query, $config, $mapper, $noHostScope, $endSession, $secondary);
    php_persistence_example_assert($secondary === [], 'no recovery failed');
} catch (Throwable $caught) {
    $exampleFailure = $caught;

    throw $caught;
} finally {
    $dropped = php_persistence_example_cleanup($host, $endSession, static function () use ($admin, $table): void {
        if ($admin->exec("DROP TABLE IF EXISTS `{$table}`") === false) {
            throw new RuntimeException('The fixture table drop was not acknowledged.');
        }
    }, $exampleFailure, $secondary);
    foreach ($secondary as $evidence) {
        fwrite(STDERR, 'Secondary recovery or cleanup failure: ' . $evidence::class . ': ' . $evidence->getMessage() . "\n");
    }
    if (! $dropped) {
        fwrite(STDERR, "The fixture table {$table} is left for the disposable database's lifecycle cleanup.\n");
    }
}

echo "PAGE READ ATTEMPT OK\n";
