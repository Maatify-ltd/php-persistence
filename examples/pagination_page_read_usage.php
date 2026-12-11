<?php

declare(strict_types=1);

/**
 * Page read attempt against a disposable database. The capability was added in
 * 1.1.0 and is not in the 1.0.0 release. This example uses
 * `PdoOneShotPageReadAttempt`, added in 1.2.0 and
 * absent from the tagged 1.1.0 example, which uses `PdoPageReadAttempt`. The
 * deprecated `PdoPageReadAttempt` has the same behavior but refuses a
 * repeated or reentrant call with a native `LogicException`. Do not copy this
 * example against a tagged 1.1.0 install; use the class name of that release.
 *
 * It shows one consistent page on the Host's own PDO, the explicit
 * Host-transaction policy, and failure handling through the receipt. The
 * usage helper creates a new attempt for each invocation and hands it to the
 * Host, so a receipt always belongs to the invocation that produced it. After
 * a failure of that invocation the Host applies the receipt's Host action
 * before any further SQL on the same PDO and rethrows the original failure
 * unchanged, whatever happens during recovery; nothing is retried. A failed or unacknowledged recovery stops all use of the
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
 * stopped with that proof (or never opened, which has no session identity).
 * The session identity is the exact canonical decimal string the server
 * reports, read once under the Host's own authority; it is never narrowed to
 * an integer, so a very large id is preserved for the retirement proof.
 *
 * @return array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'}
 */
function php_persistence_example_host(PDO $pdo): array
{
    return ['pdo' => $pdo, 'session' => php_persistence_example_session_id($pdo), 'state' => 'usable'];
}

/** @param array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'} $host */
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
 * it stays `unresolved`, including when no session identity was ever recorded.
 * Never throws: a failure is returned as secondary evidence so it cannot
 * replace the original failure.
 *
 * @param array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'} $host
 * @param Closure(string): void $endSession Ends the server session from another connection and returns only after its absence is confirmed; throws otherwise.
 * @return list<Throwable>
 */
function php_persistence_example_retire(array &$host, Closure $endSession): array
{
    $host['pdo'] = null;
    $host['state'] = 'unresolved';
    if ($host['session'] === null) {
        return [new LogicException('The Host session identity was never recorded, so its end cannot be proven.')];
    }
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
 * @param array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'} $host
 * @param Closure(PDO): bool $resolveHostScope Resolves the Host's own scope on the same session and returns its acknowledgement.
 * @param Closure(string): void $endSession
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
 * Runs one attempt on the Host connection and owns that attempt: it creates a
 * new attempt for this invocation only and hands it to the Host in
 * `$output['attempt']` so the Host can read its receipt after the call returns
 * or throws. `$output` is reset first, so `attempt` is `null` when the call is
 * refused before any attempt exists and the exact new attempt once it is
 * created; a value from an earlier invocation never survives in it. The Host
 * PDO is checked before any attempt exists, so a stopped connection is refused
 * without recovery: no receipt, old or null, is applied to a call that never
 * ran. The Host's supported boundary is one serialized invocation per Host
 * connection. Only a failure of the attempt's own `run()` applies that
 * attempt's receipt Host action before any further SQL on that PDO, records
 * any recovery failure in $secondary, and rethrows the original failure
 * unchanged. Do not read `$output` from the mapper.
 *
 * @template TItem of array<array-key, mixed>|object
 * @param array{attempt: ?PdoOneShotPageReadAttempt} $output
 * @param array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'} $host
 * @param callable(array<string, mixed>): TItem $mapper
 * @param Closure(PDO): bool $resolveHostScope
 * @param Closure(string): void $endSession
 * @param list<Throwable> $secondary
 * @return PageResultDTO<TItem>
 */
function php_persistence_example_read_page(
    PageReadPolicyEnum $policy,
    array &$output,
    array &$host,
    PdoPaginationQueryDescriptor $query,
    PaginationConfig $config,
    callable $mapper,
    Closure $resolveHostScope,
    Closure $endSession,
    array &$secondary,
): PageResultDTO {
    $output = ['attempt' => null];
    $pdo = php_persistence_example_host_pdo($host);
    $invocation = new PdoOneShotPageReadAttempt($policy);
    $output['attempt'] = $invocation;
    try {
        return $invocation->run($pdo, $query, new PageRequest(), $config, $mapper);
    } catch (Throwable $failure) {
        php_persistence_example_fail_after_host_action($failure, $invocation->settlement()?->hostAction, $host, $resolveHostScope, $endSession, $secondary);
    }
}

/**
 * Applies the Host action for a failed attempt, records any recovery failure
 * in $secondary, and always rethrows the original failure itself.
 *
 * @param array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'} $host
 * @param Closure(PDO): bool $resolveHostScope
 * @param Closure(string): void $endSession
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
 * @param array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'} $host
 * @param Closure(string): void $endSession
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
 * @param Closure(string): (int|false) $kill Sends KILL CONNECTION for the session.
 * @param Closure(string): bool $isPresent Whether the session is still listed; throws when that cannot be read.
 * @param (Closure(): float)|null $now Monotonic seconds.
 * @param (Closure(): void)|null $pause Waits briefly between observations.
 */
function php_persistence_example_end_session(
    string $session,
    Closure $kill,
    Closure $isPresent,
    float $deadlineSeconds,
    ?Closure $now = null,
    ?Closure $pause = null,
): void {
    if (preg_match('/\A[1-9][0-9]*\z/', $session) !== 1) {
        throw new RuntimeException('Invalid session identity');
    }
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
$endSession = static function (string $session) use ($admin): void {
    php_persistence_example_end_session(
        $session,
        static fn(string $id): int|false => $admin->exec('KILL CONNECTION ' . $id),
        // The fixture account sees its own sessions; a killed session stays listed until the server removes it.
        static fn(string $id): bool => php_persistence_example_session_listed($admin, $id),
        5.0,
    );
};
$table = php_persistence_example_table_name('page_read');
$admin->exec("CREATE TABLE `{$table}` (id INT PRIMARY KEY, visible TINYINT NOT NULL) ENGINE=InnoDB");
// No Host session is open yet.
$host = ['pdo' => null, 'session' => null, 'state' => 'retired'];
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
    $read = ['attempt' => null];
    $page = php_persistence_example_read_page(PageReadPolicyEnum::SnapshotRequired, $read, $host, $query, $config, $mapper, $noHostScope, $endSession, $secondary);
    php_persistence_example_assert($page->total === 3 && $page->filtered === 2 && $page->data === [['id' => 1], ['id' => 3]], 'unexpected page');
    php_persistence_example_assert($read['attempt']?->settlement()?->consistency === PageReadConsistencyEnum::SingleSnapshot, 'one owned snapshot');
    php_persistence_example_assert(! php_persistence_example_host_pdo($host)->inTransaction(), 'the owned read is finished');

    // Inside its own transaction, the Host selects the Host-managed policy explicitly.
    php_persistence_example_host_pdo($host)->beginTransaction();
    $hostRead = ['attempt' => null];
    php_persistence_example_read_page(PageReadPolicyEnum::SnapshotOrHostTransaction, $hostRead, $host, $query, $config, $mapper, $rollBackHostScope, $endSession, $secondary);
    php_persistence_example_assert($hostRead['attempt']?->settlement()?->consistency === PageReadConsistencyEnum::HostDefined, 'the Host transaction defines consistency');
    php_persistence_example_assert(php_persistence_example_host_pdo($host)->inTransaction(), 'the Host transaction is untouched');
    php_persistence_example_host_pdo($host)->commit();

    // Owned read, mapper failure: the attempt rolls back and confirms the idle session (action NONE).
    $mapperFailure = new RuntimeException('Example mapper failure.');
    $failingMapper = static fn(array $row): never => throw $mapperFailure;
    $ownedFailure = ['attempt' => null];
    $ownedError = php_persistence_example_expect_failure(
        static function () use (&$ownedFailure, &$host, &$secondary, $query, $config, $failingMapper, $noHostScope, $endSession): void {
            php_persistence_example_read_page(PageReadPolicyEnum::SnapshotRequired, $ownedFailure, $host, $query, $config, $failingMapper, $noHostScope, $endSession, $secondary);
        },
        static fn(Throwable $failure): bool => $failure === $mapperFailure,
        'the owned mapper failure did not occur',
    );
    // Consumed only when its own receipt and the idle PDO confirm the rollback; otherwise the mapper failure escapes unchanged.
    php_persistence_example_accept_proven_failure($ownedError, static fn(): bool => $ownedFailure['attempt']?->settlement()?->hostAction === PageReadHostActionEnum::None
        && $host['state'] === 'usable'
        && ! php_persistence_example_host_pdo($host)->inTransaction());

    // Host-managed read, mapper failure: the same session was observed, so the Host resolves its own scope.
    php_persistence_example_host_pdo($host)->beginTransaction();
    $hostFailure = ['attempt' => null];
    $hostError = php_persistence_example_expect_failure(
        static function () use (&$hostFailure, &$host, &$secondary, $query, $config, $failingMapper, $rollBackHostScope, $endSession): void {
            php_persistence_example_read_page(PageReadPolicyEnum::SnapshotOrHostTransaction, $hostFailure, $host, $query, $config, $failingMapper, $rollBackHostScope, $endSession, $secondary);
        },
        static fn(Throwable $failure): bool => $failure === $mapperFailure,
        'the Host-managed mapper failure did not occur',
    );
    // Consumed only when its receipt asked for the Host's own resolution and that resolution left the PDO usable and idle.
    php_persistence_example_accept_proven_failure($hostError, static fn(): bool => $hostFailure['attempt']?->settlement()?->hostAction === PageReadHostActionEnum::ResolveHostScope
        && $host['state'] === 'usable'
        && ! php_persistence_example_host_pdo($host)->inTransaction());

    // The Host session is lost while the page is read: the attempt cannot confirm it and the Host stops the PDO.
    $lostSession = $host['session'];
    if ($lostSession === null) {
        throw new LogicException('The Host session identity was recorded when the connection was opened.');
    }
    $loss = ['acknowledged' => false, 'failure' => null];
    $lostRead = ['attempt' => null];
    $lostError = php_persistence_example_expect_failure(
        static function () use (&$lostRead, &$host, &$secondary, &$loss, $admin, $lostSession, $query, $config, $mapper, $noHostScope, $endSession): void {
            php_persistence_example_read_page(PageReadPolicyEnum::SnapshotRequired, $lostRead, $host, $query, $config, static function (array $row) use ($admin, $lostSession, $mapper, &$loss): array {
                // Simulates a connection loss from outside; the mapper never uses the Host PDO. A setup that is not
                // acknowledged or that throws is its own fixture failure: it stops here and is never sent again.
                php_persistence_example_simulate_session_loss($admin, $lostSession, $loss);

                return $mapper($row);
            }, $noHostScope, $endSession, $secondary);
        },
        // Only a candidate: the class alone does not prove where the failure came from. The proof below does.
        static fn(Throwable $failure): bool => $failure instanceof PDOException,
        'A lost session never returns a page.',
    );
    // Consumed only when the simulated loss was acknowledged, its own receipt asked to stop, and the Host's recovery confirmed it.
    php_persistence_example_accept_proven_failure($lostError, static fn(): bool => $loss['acknowledged']
        && $loss['failure'] === null
        && $lostRead['attempt']?->settlement()?->hostAction === PageReadHostActionEnum::StopAndReconcileConnection
        && $host['state'] === 'retired'
        && $host['pdo'] === null
        && $secondary === []);
    php_persistence_example_assert($lostRead['attempt']?->settlement()?->hostAction === PageReadHostActionEnum::StopAndReconcileConnection, 'an unconfirmed session must be stopped');
    php_persistence_example_assert($host['state'] === 'retired' && $host['pdo'] === null, 'the Host stopped the PDO and confirmed its session ended');
    // Further work uses a new Host connection.
    $host = php_persistence_example_host(php_persistence_example_connect());
    $next = ['attempt' => null];
    php_persistence_example_read_page(PageReadPolicyEnum::SnapshotRequired, $next, $host, $query, $config, $mapper, $noHostScope, $endSession, $secondary);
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
