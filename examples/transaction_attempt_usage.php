<?php

declare(strict_types=1);

/**
 * Transaction attempt against a disposable database. The capability was added
 * in 1.1.0 and is not in the 1.0.0 release. This example uses
 * `PdoOneShotTransactionAttempt` (added in 1.2.0): the deprecated
 * `PdoTransactionAttempt` has the same behavior but refuses a repeated or
 * reentrant call with a native `LogicException`.
 *
 * It shows simple and explicit-decision writes on the Host's own PDO, both in
 * an owned transaction and inside a Host transaction, and failure handling
 * through the receipt. Every attempt is kept so its receipt can be read. After
 * a failure the Host applies the receipt's Host action before any further SQL
 * on the same PDO and rethrows the original failure unchanged, whatever
 * happens during recovery; the work is never replayed automatically. A failed
 * or unacknowledged recovery stops all use of the PDO at once. Fixture setup
 * and cleanup use a separate connection, and the fixture table is dropped only
 * when no Host session is left unresolved. In a Composer project, copy this
 * file and _bootstrap.php to examples/ and run this example there.
 */
use Maatify\PhpPersistence\Transaction\Command\TransactionDecisionCommand;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptConnectionObservationEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Repository\PdoOneShotTransactionAttempt;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/_bootstrap.php';

/**
 * The Host's connection as an application would hold it. `usable` may run
 * SQL, `unresolved` was stopped without proof that its server session ended,
 * and `retired` was stopped with that proof (or never opened, which has no
 * session identity). The session identity is the exact canonical decimal
 * string the server reports, read once under the Host's own authority and never
 * narrowed to an integer.
 *
 * @return array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'}
 */
function php_persistence_example_tx_host(PDO $pdo): array
{
    return ['pdo' => $pdo, 'session' => php_persistence_example_session_id($pdo), 'state' => 'usable'];
}

/** @param array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'} $host */
function php_persistence_example_tx_pdo(array $host): PDO
{
    if ($host['state'] !== 'usable' || $host['pdo'] === null) {
        throw new LogicException('A stopped Host connection is never used again.');
    }

    return $host['pdo'];
}

/**
 * Stops all use of the Host PDO first, then asks for its server session to
 * end. `retired` only after that end is confirmed; a session whose identity
 * was never recorded stays `unresolved`. Never throws.
 *
 * @param array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'} $host
 * @param Closure(string): void $endSession Returns only after the session's absence is confirmed; throws otherwise.
 * @return list<Throwable>
 */
function php_persistence_example_tx_retire(array &$host, Closure $endSession): array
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
 * Applies the receipt's Host action for a failed attempt, records any
 * recovery failure in $secondary, and always rethrows the original failure.
 * NONE needs no extra action; it is not a certificate for unlimited reuse.
 * RESOLVE_HOST_SCOPE runs the Host's own resolution, which must acknowledge
 * success; otherwise the connection is stopped.
 *
 * @param array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'} $host
 * @param Closure(PDO): bool $resolveHostScope
 * @param Closure(string): void $endSession
 * @param list<Throwable> $secondary
 *
 * @throws Throwable The original failure, always.
 */
function php_persistence_example_tx_fail(
    Throwable $failure,
    ?TransactionAttemptHostActionEnum $action,
    array &$host,
    Closure $resolveHostScope,
    Closure $endSession,
    array &$secondary,
): never {
    if ($action === TransactionAttemptHostActionEnum::ResolveHostScope) {
        try {
            if ($resolveHostScope(php_persistence_example_tx_pdo($host)) !== true) {
                $secondary[] = new RuntimeException('The Host scope resolution was not acknowledged.');
                $secondary = [...$secondary, ...php_persistence_example_tx_retire($host, $endSession)];
            }
        } catch (Throwable $resolutionFailure) {
            $secondary = [...$secondary, $resolutionFailure, ...php_persistence_example_tx_retire($host, $endSession)];
        }
    } elseif ($action !== TransactionAttemptHostActionEnum::None) {
        $secondary = [...$secondary, ...php_persistence_example_tx_retire($host, $endSession)];
    }

    throw $failure;
}

/**
 * Fixture-only end of a stopped Host session from the separate fixture
 * connection. An acknowledged KILL is only a request, so this returns only
 * after a bounded observation confirms the session is absent; otherwise it
 * throws and the session stays unresolved. KILL is sent once.
 *
 * @param Closure(string): (int|false) $kill
 * @param Closure(string): bool $isPresent Whether the session is still listed; throws when that cannot be read.
 */
function php_persistence_example_tx_end_session(string $session, Closure $kill, Closure $isPresent, float $deadlineSeconds): void
{
    if (preg_match('/\A[1-9][0-9]*\z/', $session) !== 1) {
        throw new RuntimeException('Invalid session identity');
    }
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
    $deadline = hrtime(true) / 1e9 + $deadlineSeconds;
    while ($isPresent($session)) {
        if (hrtime(true) / 1e9 >= $deadline) {
            throw new RuntimeException('The stopped Host session was still present at the deadline.');
        }
        usleep(50_000);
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
    php_persistence_example_tx_end_session(
        $session,
        static fn(string $id): int|false => $admin->exec('KILL CONNECTION ' . $id),
        static fn(string $id): bool => php_persistence_example_session_listed($admin, $id),
        5.0,
    );
};
$table = php_persistence_example_table_name('transaction_attempt');
$admin->exec("CREATE TABLE `{$table}` (id INT PRIMARY KEY, v INT NOT NULL) ENGINE=InnoDB");
$count = static function () use ($admin, $table): int {
    $statement = $admin->query("SELECT COUNT(*) FROM `{$table}`");

    return $statement === false ? -1 : php_persistence_example_to_int($statement->fetchColumn());
};
// No Host session is open yet.
$host = ['pdo' => null, 'session' => null, 'state' => 'retired'];
/** @var list<Throwable> $secondary */
$secondary = [];
$noHostScope = static fn(PDO $pdo): bool => false;

$exampleFailure = null;
try {
    $host = php_persistence_example_tx_host(php_persistence_example_connect());
    $pdo = php_persistence_example_tx_pdo($host);

    // Simple use: the callback result is returned after the owned transaction commits.
    $write = new PdoOneShotTransactionAttempt();
    $inserted = $write->run($pdo, static fn(): int|false => $pdo->exec("INSERT INTO `{$table}` VALUES (1, 10)"));
    php_persistence_example_assert($inserted === 1 && $count() === 1, 'the owned write is committed');
    php_persistence_example_assert($write->settlement()?->operationOutcome === TransactionAttemptOperationOutcomeEnum::Committed, 'committed');

    // An explicit decision: discard rolls the work back and still returns the payload.
    $check = new PdoOneShotTransactionAttempt();
    $reason = $check->runWithDecision($pdo, static function () use ($pdo, $table): TransactionDecisionCommand {
        $pdo->exec("INSERT INTO `{$table}` VALUES (2, 20)");

        return TransactionDecisionCommand::discard('limit exceeded');
    });
    php_persistence_example_assert($reason === 'limit exceeded' && $count() === 1, 'the discarded write is rolled back');

    // Inside its own transaction the Host keeps control: the work stays pending until the Host commits.
    $pdo->beginTransaction();
    $pdo->exec("INSERT INTO `{$table}` VALUES (3, 30)");
    $inHost = new PdoOneShotTransactionAttempt();
    $inHost->run($pdo, static fn(): int|false => $pdo->exec("INSERT INTO `{$table}` VALUES (4, 40)"));
    php_persistence_example_assert($inHost->settlement()?->operationOutcome === TransactionAttemptOperationOutcomeEnum::PendingHost, 'pending for the Host');
    php_persistence_example_assert($pdo->inTransaction() && $count() === 1, 'nothing is visible before the Host commits');
    $pdo->commit();
    php_persistence_example_assert($count() === 3, 'the Host committed both writes');

    // The ids a connection sees, in order, with the cursor closed. The admin connection sees only what is committed.
    $ids = static function (PDO $connection) use ($table): array {
        $rows = $connection->query("SELECT id FROM `{$table}` ORDER BY id");
        if ($rows === false) {
            throw new RuntimeException('Could not read the fixture ids.');
        }
        $found = array_map(php_persistence_example_to_int(...), $rows->fetchAll(PDO::FETCH_COLUMN));
        php_persistence_example_assert($rows->closeCursor(), 'the id read must release its cursor');

        return $found;
    };

    // An explicit Apply commits the owned transaction and returns its payload unchanged.
    $apply = new PdoOneShotTransactionAttempt();
    $payload = $apply->runWithDecision($pdo, static function () use ($pdo, $table): TransactionDecisionCommand {
        $pdo->exec("INSERT INTO `{$table}` VALUES (6, 60)");

        return TransactionDecisionCommand::apply(['id' => 6]);
    });
    $receipt = $apply->settlement();
    php_persistence_example_assert(
        $receipt?->ownership === TransactionAttemptOwnershipEnum::Owned
            && $receipt->operationOutcome === TransactionAttemptOperationOutcomeEnum::Committed
            && $receipt->transactionOutcome === TransactionAttemptTransactionOutcomeEnum::Committed
            && $receipt->connectionObservation === TransactionAttemptConnectionObservationEnum::IdleObserved
            && $receipt->hostAction === TransactionAttemptHostActionEnum::None,
        'the receipt confirms an owned commit and an idle session before any further SQL',
    );
    php_persistence_example_assert($payload === ['id' => 6] && $ids($admin) === [1, 3, 4, 6], 'the applied row is committed and the payload passes through');

    // A Host-local Discard undoes only the attempt's own work: the Host's earlier row and its transaction stay.
    $pdo->beginTransaction();
    $pdo->exec("INSERT INTO `{$table}` VALUES (7, 70)");
    $local = new PdoOneShotTransactionAttempt();
    $localReason = $local->runWithDecision($pdo, static function () use ($pdo, $table): TransactionDecisionCommand {
        $pdo->exec("INSERT INTO `{$table}` VALUES (8, 80)");

        return TransactionDecisionCommand::discard('rejected by policy');
    });
    $receipt = $local->settlement();
    php_persistence_example_assert(
        $receipt?->ownership === TransactionAttemptOwnershipEnum::HostSavepoint
            && $receipt->operationOutcome === TransactionAttemptOperationOutcomeEnum::LocalUndone
            && $receipt->transactionOutcome === TransactionAttemptTransactionOutcomeEnum::NotOwnedPending
            && $receipt->connectionObservation === TransactionAttemptConnectionObservationEnum::ActiveObserved
            && $receipt->hostAction === TransactionAttemptHostActionEnum::None,
        'the receipt confirms a local undo and that the Host transaction continues, before the Host commits',
    );
    php_persistence_example_assert($localReason === 'rejected by policy' && $pdo->inTransaction(), 'the discard payload passes through and the Host transaction stays active');
    php_persistence_example_assert($ids($pdo) === [1, 3, 4, 6, 7], 'inside the Host transaction row 7 survives and row 8 is undone');
    php_persistence_example_assert($ids($admin) === [1, 3, 4, 6], 'another connection sees neither row before the Host commits');
    $pdo->commit();
    php_persistence_example_assert($ids($admin) === [1, 3, 4, 6, 7], 'the Host committed its own row 7 and not the discarded row 8');

    // A failure keeps its identity; a confirmed rollback needs no Host action. The failure is consumed only when the
    // intended duplicate key is proven and its own receipt confirms a rollback; any other failure escapes unchanged.
    $duplicate = new PdoOneShotTransactionAttempt();
    $duplicateError = php_persistence_example_expect_failure(
        static fn(): mixed => $duplicate->run($pdo, static fn(): int|false => $pdo->exec("INSERT INTO `{$table}` VALUES (1, 11)")),
        static fn(Throwable $failure): bool => $failure instanceof PDOException && ($failure->errorInfo[1] ?? null) === 1062,
        'the duplicate-key failure did not occur',
    );
    php_persistence_example_accept_proven_failure($duplicateError, static fn(): bool => $duplicate->settlement()?->operationOutcome === TransactionAttemptOperationOutcomeEnum::RolledBack
        && $duplicate->settlement()->hostAction === TransactionAttemptHostActionEnum::None);

    // The Host session is lost inside the callback: the attempt cannot confirm it, so the Host stops the PDO.
    $lostSession = $host['session'];
    if ($lostSession === null) {
        throw new LogicException('The Host session identity was recorded when the connection was opened.');
    }
    $lost = new PdoOneShotTransactionAttempt();
    $loss = ['acknowledged' => false, 'failure' => null];
    $lostFailure = php_persistence_example_expect_failure(
        static function () use ($lost, $admin, $pdo, $table, $lostSession, &$loss): void {
            $lost->run($pdo, static function () use ($admin, $pdo, $table, $lostSession, &$loss): void {
                // Simulates a connection loss from outside; the callback never uses the admin connection otherwise.
                // A setup that is not acknowledged or that throws is its own fixture failure: it stops here, before the insert.
                php_persistence_example_simulate_session_loss($admin, $lostSession, $loss);
                $pdo->exec("INSERT INTO `{$table}` VALUES (5, 50)");
            });
        },
        // Only a candidate: the class alone does not prove where the failure came from. The proof below does.
        static fn(Throwable $failure): bool => $failure instanceof PDOException,
        'A lost session never returns normally.',
    );
    // Consumed only when the simulated loss was acknowledged and the attempt's own receipt asks to stop the connection.
    php_persistence_example_accept_proven_failure($lostFailure, static fn(): bool => $loss['acknowledged']
        && $loss['failure'] === null
        && $lost->settlement()?->hostAction === TransactionAttemptHostActionEnum::StopAndReconcileConnection);
    $rethrown = null;
    try {
        // In an application this helper runs inside the catch block and the original failure propagates.
        php_persistence_example_tx_fail($lostFailure, $lost->settlement()?->hostAction, $host, $noHostScope, $endSession, $secondary);
    } catch (Throwable $escaped) {
        $rethrown = $escaped;
    }
    unset($pdo);
    if ($rethrown !== $lostFailure || $host['state'] !== 'retired' || $secondary !== []) {
        // The Host's recovery was not confirmed: the original failure escapes and the recovery evidence stays secondary.
        throw $lostFailure;
    }
    php_persistence_example_assert($count() === 5, 'nothing more was written');
} catch (Throwable $caught) {
    $exampleFailure = $caught;

    throw $caught;
} finally {
    $pdo = null;
    if ($host['state'] === 'usable' && $exampleFailure !== null) {
        $secondary = [...$secondary, ...php_persistence_example_tx_retire($host, $endSession)];
    }
    foreach ($secondary as $evidence) {
        fwrite(STDERR, 'Secondary recovery or cleanup failure: ' . $evidence::class . ': ' . $evidence->getMessage() . "\n");
    }
    if ($host['state'] === 'unresolved') {
        fwrite(STDERR, "The fixture table {$table} is left for the disposable database's lifecycle cleanup.\n");
    } else {
        php_persistence_example_drop_fixture(static fn(): int|false => $admin->exec("DROP TABLE IF EXISTS `{$table}`"), $exampleFailure);
    }
}

echo "TRANSACTION ATTEMPT OK\n";
