<?php

declare(strict_types=1);

/**
 * Matched mutation by a complete unique identity against a disposable database. Added in 1.1.0:
 * this capability is not in the 1.0.0 release.
 *
 * This copy of the example creates its attempts with PdoSafeMatchedMutationAttempt::withLifecycleFailures(),
 * added in 1.2.0 and absent from 1.1.0: run it from a source checkout, a candidate build, or the installed
 * 1.2.0 package once it is published. A Stable 1.1.0 consumer uses the published
 * `new PdoSafeMatchedMutationAttempt()` (same behavior, LogicException lifecycle refusal) and should use the
 * example of its tag.
 *
 * Basic: a table keyed by one textual code. Register a trusted plan once, then pass only the PDO, the
 * identity (a scalar, or the exact column => value map) and the changed values. The ownership is chosen
 * from the connection's proven state: an idle session with autocommit enabled is Owned and the change is
 * durable when the call returns; inside your own transaction it is JoinHost and the change is only
 * pending in that transaction until you end it.
 *
 * Professional: a composite tenant and code identity, with an explicit Owned and an explicit JoinHost,
 * each proven on the full key against an independent observer, and a refused mismatch.
 *
 * Edge identities: a binary key is matched byte for byte, including NUL and non-text bytes, and an unsigned BIGINT
 * above PHP_INT_MAX is given as a decimal string. Neither is ever conflated with its neighbour.
 *
 * After every return or throw, read the receipt before any other SQL on the PDO. The receipt is not
 * permission to run SQL: a no-authority or discard receipt means this attempt grants nothing, and the
 * Host decides about its own transaction and PDO. The attempt does not retire a PDO and does not send
 * outer cleanup, so do not wrap it in a runner that does. The PDO is built eligible by the Host: this
 * example sets multi-statements off at construction, because the library cannot change it afterwards.
 * In a Composer project, copy this file and _bootstrap.php to examples/ and run it there.
 */
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO as Settlement;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/_bootstrap.php';

/**
 * What the receipt alone lets the Host do next. None of these is a way to retry or to send SQL on this PDO.
 *
 * @return 'idle-confirmed'|'host-transaction-active'|'no-authority'|'discard'
 */
function php_persistence_example_identity_next(Attempt $attempt): string
{
    return match ($attempt->settlement()?->disposition) {
        // Owned finished and the idle session is confirmed. Nothing is pending.
        Disposition::IdleConfirmed => 'idle-confirmed',
        // Your own transaction is still active and the change in it is pending. You decide how it ends.
        Disposition::HostActiveConfirmed => 'host-transaction-active',
        // This attempt was refused and started nothing. The connection may still be claimed or retired:
        // use the Host's own authority over the PDO, never a generic continue.
        Disposition::NoAccess => 'no-authority',
        // DiscardRequired, or no receipt at all: stop every alias, reconcile the outcome and retire the PDO.
        default => 'discard',
    };
}

/**
 * Settles the one failure this example expects, a duplicate-key UPDATE, without ever replacing the first Throwable.
 * The receipt, read before any SQL, must prove a confirmed outcome: the UPDATE stage failed with 23000/1062, only
 * this operation was undone, and the Host's own transaction is confirmed active. Anything else, including a
 * missing receipt, a refusal or a retirement, gets no cleanup on the PDO and the same first Throwable is rethrown;
 * a local undo alone is not enough when the disposition requires a discard. Only the confirmed outcome lets the
 * Host end its own transaction, and a failure of that end is kept as a separate secondary failure.
 *
 * @param Closure(): bool $hostRollback
 * @param list<Throwable> $secondary
 *
 * @throws Throwable The first failure, whenever the outcome is not the expected and fully settled one.
 */
function php_persistence_example_identity_expected_failure(?Settlement $receipt, ?Throwable $first, Closure $hostRollback, array &$secondary): void
{
    if ($first === null) {
        throw new RuntimeException('The expected failure did not occur.');
    }
    if ($receipt?->operationOutcome !== Effect::LocalUndone
        || $receipt->transactionOutcome !== Transaction::HostActive
        || $receipt->disposition !== Disposition::HostActiveConfirmed
        || $receipt->failureStage !== Stage::Update
        || $receipt->sqlState !== '23000'
        || $receipt->driverCode !== 1062
    ) {
        throw $first;
    }
    try {
        if ($hostRollback() !== true) {
            throw new RuntimeException('The Host rollback was not acknowledged.');
        }
    } catch (Throwable $rollbackFailure) {
        $secondary[] = $rollbackFailure;

        throw $first;
    }
}

/**
 * Drops one fixture table. A cleanup failure never replaces a failure already in flight, and without one
 * it fails the example: a green run must have cleaned up.
 *
 * @param Closure(): mixed $drop
 */
function php_persistence_example_identity_cleanup(Closure $drop, ?Throwable $inFlight): void
{
    try {
        if ($drop() === false) {
            throw new RuntimeException('The fixture cleanup was not acknowledged.');
        }
    } catch (Throwable $cleanup) {
        if ($inFlight === null) {
            throw $cleanup;
        }
        fwrite(STDERR, 'Fixture cleanup failed: ' . $cleanup->getMessage() . "\n");
    }
}

$exampleScript = $_SERVER['SCRIPT_FILENAME'] ?? null;
if (!is_string($exampleScript) || realpath($exampleScript) !== __FILE__) {
    // Included by a test of the helpers above: define them only.
    return;
}

$schema = php_persistence_example_env('PHP_PERSISTENCE_IT_DATABASE');
$catalog = php_persistence_example_table_name('identity_catalog');
$tenants = php_persistence_example_table_name('identity_tenants');
$binaries = php_persistence_example_table_name('identity_binary');
$wide = php_persistence_example_table_name('identity_wide');
$pdo = new PDO(
    'mysql:host=' . php_persistence_example_env('PHP_PERSISTENCE_IT_HOST')
        . ';port=' . php_persistence_example_env('PHP_PERSISTENCE_IT_PORT') . ';dbname=' . $schema . ';charset=utf8mb4',
    php_persistence_example_env('PHP_PERSISTENCE_IT_USER'),
    php_persistence_example_env('PHP_PERSISTENCE_IT_PASSWORD'),
    // Eligible by construction: the library cannot switch multi-statements off afterwards.
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false],
);
$observer = php_persistence_example_connect();
$observer->exec("CREATE TABLE $catalog (code VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL PRIMARY KEY, label VARCHAR(32) NOT NULL, UNIQUE KEY uq_label (label)) ENGINE=InnoDB");
$observer->exec("CREATE TABLE $tenants (tenant_id BIGINT UNSIGNED NOT NULL, code VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, label VARCHAR(32) NOT NULL, PRIMARY KEY (tenant_id, code)) ENGINE=InnoDB");
$observer->exec("CREATE TABLE $binaries (token VARBINARY(16) NOT NULL PRIMARY KEY, label VARCHAR(32) NOT NULL) ENGINE=InnoDB");
$observer->exec("CREATE TABLE $wide (id BIGINT UNSIGNED NOT NULL PRIMARY KEY, label VARCHAR(32) NOT NULL) ENGINE=InnoDB");

/** One independent read per key component: the observer sees only what is committed. */
$labelOf = static function (string $table, string $code, ?int $tenant = null) use ($observer): string {
    $sql = "SELECT label FROM $table WHERE code = ?" . ($tenant === null ? '' : ' AND tenant_id = ?');
    $statement = php_persistence_example_require_statement($observer->prepare($sql), 'Cannot prepare the observer read');
    $statement->execute($tenant === null ? [$code] : [$code, $tenant]);
    $value = php_persistence_example_to_string($statement->fetchColumn());
    php_persistence_example_assert($statement->closeCursor(), 'Cannot close the observer read');

    return $value;
};

$exampleFailure = null;
$secondary = [];
try {
    $observer->exec("INSERT INTO $catalog (code, label) VALUES ('ABC-001', 'original'), ('ABC-002', 'second')");
    $observer->exec("INSERT INTO $tenants (tenant_id, code, label) VALUES (42, 'ABC-001', 'a'), (42, 'ABC-002', 'b'), (43, 'ABC-001', 'c')");

    // ---- Basic: one textual identity -------------------------------------------------------------------------------
    echo "Input -> a catalog keyed by the textual code; 'ABC-001' is renamed, 'ABC-002' is its neighbour\n";
    $plan = new SafeMatchedIdentityMutationPlan(schema: $schema, table: $catalog, keyColumns: ['code' => Domain::text()], writableColumns: ['label']);

    $durable = Attempt::withLifecycleFailures();
    php_persistence_example_assert($durable->runByIdentity($pdo, $plan, 'ABC-001', ['label' => 'renamed']), 'The scalar identity must match');
    php_persistence_example_assert(php_persistence_example_identity_next($durable) === 'idle-confirmed', 'An idle session ends Owned and confirmed');
    php_persistence_example_assert($labelOf($catalog, 'ABC-001') === 'renamed' && $labelOf($catalog, 'ABC-002') === 'second', 'Only the identified row changed, and it is durable');
    $absent = Attempt::withLifecycleFailures();
    php_persistence_example_assert(!$absent->runByIdentity($pdo, $plan, ['code' => 'MISSING'], ['label' => 'unused']), 'A missing identity returns false, given as a map');
    php_persistence_example_assert($absent->settlement()?->operationOutcome === Effect::NoMatch, 'Absence carries its own evidence, it is not a failure');
    echo "Result -> an idle session ran Owned and durable; an unknown identity returned false and changed nothing\n";

    $pdo->beginTransaction();
    $pending = Attempt::withLifecycleFailures();
    php_persistence_example_assert($pending->runByIdentity($pdo, $plan, 'ABC-002', ['label' => 'second renamed']), 'The joined change must match');
    php_persistence_example_assert($pending->settlement()?->operationOutcome === Effect::PendingHost, 'True inside your transaction is pending, not durable');
    php_persistence_example_assert(php_persistence_example_identity_next($pending) === 'host-transaction-active', 'The Host owns the outer end');
    php_persistence_example_assert($labelOf($catalog, 'ABC-002') === 'second', 'Other sessions do not see the pending change');
    $pdo->commit();
    php_persistence_example_assert($labelOf($catalog, 'ABC-002') === 'second renamed' && $labelOf($catalog, 'ABC-001') === 'renamed', 'The Host commit made it durable');
    echo "Boundary -> inside the caller's transaction the same call joined it; the caller's commit made it durable\n";

    // Failure: a duplicate label violates a unique key inside the UPDATE.
    $pdo->beginTransaction();
    $failing = Attempt::withLifecycleFailures();
    $driverFailure = null;
    try {
        $failing->runByIdentity($pdo, $plan, 'ABC-002', ['label' => 'renamed']);
    } catch (PDOException $driverFailure) {
        // The first Throwable is kept. The receipt is read before any other SQL on this PDO.
    }
    php_persistence_example_identity_expected_failure($failing->settlement(), $driverFailure, static fn(): bool => $pdo->rollBack(), $secondary);
    php_persistence_example_assert($labelOf($catalog, 'ABC-002') === 'second renamed', 'The Host ended its own transaction and nothing of the failed call remains');
    echo "Failure -> the driver exception escaped, the receipt named the stage and code, and the Host ended its own transaction\n";

    // ---- Professional: composite identity with explicit ownership --------------------------------------------------
    $composite = new SafeMatchedIdentityMutationPlan(
        schema: $schema,
        table: $tenants,
        keyColumns: ['tenant_id' => Domain::integer(0, '18446744073709551615'), 'code' => Domain::text()],
        writableColumns: ['label'],
    );

    $owned = Attempt::withLifecycleFailures();
    php_persistence_example_assert($owned->runByIdentity($pdo, $composite, ['code' => 'ABC-001', 'tenant_id' => 43], ['label' => 'tenant 43'], Ownership::Owned), 'The identity may be given in any order');
    php_persistence_example_assert(php_persistence_example_identity_next($owned) === 'idle-confirmed', 'Explicit Owned on an idle session is confirmed');
    php_persistence_example_assert(
        $labelOf($tenants, 'ABC-001', 43) === 'tenant 43' && $labelOf($tenants, 'ABC-001', 42) === 'a' && $labelOf($tenants, 'ABC-002', 42) === 'b',
        'Only the full key (43, ABC-001) changed: the same code of another tenant and the neighbour are untouched',
    );

    $pdo->beginTransaction();
    $joined = Attempt::withLifecycleFailures();
    php_persistence_example_assert($joined->runByIdentity($pdo, $composite, ['tenant_id' => '42', 'code' => 'ABC-001'], ['label' => 'tenant 42'], Ownership::JoinHost), 'The explicit JoinHost identity must match');
    php_persistence_example_assert($joined->settlement()?->operationOutcome === Effect::PendingHost, 'Explicit JoinHost leaves the change pending');
    php_persistence_example_assert(php_persistence_example_identity_next($joined) === 'host-transaction-active' && $pdo->inTransaction(), 'The Host transaction is still active');
    php_persistence_example_assert($labelOf($tenants, 'ABC-001', 42) === 'a', 'Other sessions do not see the pending change');
    $pdo->commit();
    php_persistence_example_assert(
        $labelOf($tenants, 'ABC-001', 42) === 'tenant 42' && $labelOf($tenants, 'ABC-001', 43) === 'tenant 43' && $labelOf($tenants, 'ABC-002', 42) === 'b',
        'The Host commit made exactly the full key (42, ABC-001) durable',
    );

    $pdo->beginTransaction();
    $mismatch = Attempt::withLifecycleFailures();
    $refused = null;
    try {
        $mismatch->runByIdentity($pdo, $composite, ['tenant_id' => 42, 'code' => 'ABC-001'], ['label' => 'never'], Ownership::Owned);
    } catch (InvalidTransactionConfigurationException $refused) {
        // An explicit mode that does not match the state is refused, and nothing was started.
    }
    php_persistence_example_assert($refused instanceof InvalidTransactionConfigurationException, 'Explicit Owned inside a Host transaction is refused');
    php_persistence_example_assert(php_persistence_example_identity_next($mismatch) === 'no-authority', 'A refusal grants no authority and sends no work');
    php_persistence_example_assert($pdo->inTransaction(), 'The Host transaction is untouched, and only the Host ends it');
    $pdo->rollBack();
    php_persistence_example_assert($labelOf($tenants, 'ABC-001', 42) === 'tenant 42', 'The refused call changed nothing');
    echo "Professional -> a composite identity with explicit Owned and JoinHost proven on the full key, and a mismatch refused with no fallback\n";

    // ---- Edge identities: binary bytes and an unsigned BIGINT above PHP_INT_MAX -------------------------------------
    // The mutated identity holds a NUL byte and bytes that are not valid text. Its neighbour differs only by a trailing NUL.
    $binaryTokens = ["\x00\xff\x01A", "\x00\xff\x01A\x00", "\xff\xfe"];
    $insertBinary = php_persistence_example_require_statement($observer->prepare("INSERT INTO $binaries (token, label) VALUES (?, 'new')"), 'Cannot prepare the binary fixture');
    foreach ($binaryTokens as $token) {
        $insertBinary->bindValue(1, $token, PDO::PARAM_LOB);
        $insertBinary->execute();
    }
    $observer->exec("INSERT INTO $wide (id, label) VALUES (18446744073709551614, 'below'), (18446744073709551615, 'top')");
    $binaryLabel = static function (string $token) use ($observer, $binaries): string {
        $read = php_persistence_example_require_statement($observer->prepare("SELECT label FROM $binaries WHERE token = ?"), 'Cannot prepare the binary read');
        $read->bindValue(1, $token, PDO::PARAM_LOB);
        $read->execute();
        $value = php_persistence_example_to_string($read->fetchColumn());
        $read->closeCursor();

        return $value;
    };
    $binaryPlan = new SafeMatchedIdentityMutationPlan(schema: $schema, table: $binaries, keyColumns: ['token' => Domain::binary()], writableColumns: ['label']);
    $binaryAttempt = Attempt::withLifecycleFailures();
    php_persistence_example_assert($binaryAttempt->runByIdentity($pdo, $binaryPlan, $binaryTokens[0], ['label' => 'matched']), 'The binary identity must match');
    php_persistence_example_assert(
        php_persistence_example_identity_next($binaryAttempt) === 'idle-confirmed' && $binaryAttempt->settlement()?->operationOutcome === Effect::Committed,
        'The receipt must confirm an idle session and a committed change before any other SQL on this PDO',
    );
    php_persistence_example_assert(
        $binaryLabel($binaryTokens[0]) === 'matched' && $binaryLabel($binaryTokens[1]) === 'new' && $binaryLabel($binaryTokens[2]) === 'new',
        'Only the exact bytes changed: the same bytes plus a trailing NUL and an unrelated non-text key are untouched',
    );
    $widePlan = new SafeMatchedIdentityMutationPlan(schema: $schema, table: $wide, keyColumns: ['id' => Domain::integer(0, '18446744073709551615')], writableColumns: ['label']);
    $wideAttempt = Attempt::withLifecycleFailures();
    php_persistence_example_assert($wideAttempt->runByIdentity($pdo, $widePlan, '18446744073709551615', ['label' => 'changed']), 'The unsigned identity must match');
    php_persistence_example_assert(
        php_persistence_example_identity_next($wideAttempt) === 'idle-confirmed' && $wideAttempt->settlement()?->operationOutcome === Effect::Committed,
        'The receipt must confirm an idle session and a committed change before any other SQL on this PDO',
    );
    $wideRead = php_persistence_example_require_statement($observer->query("SELECT id, label FROM $wide ORDER BY id"), 'Missing wide rows');
    $wideRows = $wideRead->fetchAll(PDO::FETCH_NUM);
    $wideRead->closeCursor();
    php_persistence_example_assert($wideRows === [['18446744073709551614', 'below'], ['18446744073709551615', 'changed']], 'Only the top value changed, and its neighbour below it did not');
    echo "Edge -> a binary identity with NUL bytes and an unsigned BIGINT given as a decimal string matched exactly one row each\n";
} catch (Throwable $caught) {
    $exampleFailure = $caught;

    throw $caught;
} finally {
    // Release the fixture's variable before the observer drops its tables. An application must isolate a
    // retired connection and all its aliases. A cleanup failure never replaces the first failure.
    unset($pdo);
    foreach ($secondary as $evidence) {
        fwrite(STDERR, 'Secondary failure: ' . $evidence::class . ': ' . $evidence->getMessage() . "\n");
    }
    foreach ([$catalog, $tenants, $binaries, $wide] as $table) {
        php_persistence_example_identity_cleanup(static fn(): int|false => $observer->exec("DROP TABLE IF EXISTS $table"), $exampleFailure);
    }
}

echo "SAFE MATCHED IDENTITY MUTATION EXAMPLE OK\n";
