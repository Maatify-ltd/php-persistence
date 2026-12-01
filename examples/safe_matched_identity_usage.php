<?php

declare(strict_types=1);

/**
 * Matched mutation by a complete unique identity against a disposable database. Unreleased: this
 * capability is in the current source candidate, not in the tagged 1.0.0 release.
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
 * After every return or throw, read the receipt before any other SQL on the PDO. The receipt is not
 * permission to run SQL: a no-authority or discard receipt means this attempt grants nothing, and the
 * Host decides about its own transaction and PDO. The attempt does not retire a PDO and does not send
 * outer cleanup, so do not wrap it in a runner that does. The PDO is built eligible by the Host: this
 * example sets multi-statements off at construction, because the library cannot change it afterwards.
 * In a Composer project, copy this file and _bootstrap.php to examples/ and run it there.
 */
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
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

$schema = php_persistence_example_env('PHP_PERSISTENCE_IT_DATABASE');
$catalog = php_persistence_example_table_name('identity_catalog');
$tenants = php_persistence_example_table_name('identity_tenants');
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

/** One independent read per key component: the observer sees only what is committed. */
$labelOf = static function (string $table, string $code, ?int $tenant = null) use ($observer): string {
    $sql = "SELECT label FROM $table WHERE code = ?" . ($tenant === null ? '' : ' AND tenant_id = ?');
    $statement = php_persistence_example_require_statement($observer->prepare($sql), 'Cannot prepare the observer read');
    $statement->execute($tenant === null ? [$code] : [$code, $tenant]);
    $value = php_persistence_example_to_string($statement->fetchColumn());
    php_persistence_example_assert($statement->closeCursor(), 'Cannot close the observer read');

    return $value;
};

try {
    $observer->exec("INSERT INTO $catalog (code, label) VALUES ('ABC-001', 'original'), ('ABC-002', 'second')");
    $observer->exec("INSERT INTO $tenants (tenant_id, code, label) VALUES (42, 'ABC-001', 'a'), (42, 'ABC-002', 'b'), (43, 'ABC-001', 'c')");

    // ---- Basic: one textual identity -------------------------------------------------------------------------------
    echo "Input -> a catalog keyed by the textual code; 'ABC-001' is renamed, 'ABC-002' is its neighbour\n";
    $plan = new SafeMatchedIdentityMutationPlan(schema: $schema, table: $catalog, keyColumns: ['code' => Domain::text()], writableColumns: ['label']);

    $durable = new Attempt();
    php_persistence_example_assert($durable->runByIdentity($pdo, $plan, 'ABC-001', ['label' => 'renamed']), 'The scalar identity must match');
    php_persistence_example_assert(php_persistence_example_identity_next($durable) === 'idle-confirmed', 'An idle session ends Owned and confirmed');
    php_persistence_example_assert($labelOf($catalog, 'ABC-001') === 'renamed' && $labelOf($catalog, 'ABC-002') === 'second', 'Only the identified row changed, and it is durable');
    $absent = new Attempt();
    php_persistence_example_assert(!$absent->runByIdentity($pdo, $plan, ['code' => 'MISSING'], ['label' => 'unused']), 'A missing identity returns false, given as a map');
    php_persistence_example_assert($absent->settlement()?->operationOutcome === Effect::NoMatch, 'Absence carries its own evidence, it is not a failure');
    echo "Result -> an idle session ran Owned and durable; an unknown identity returned false and changed nothing\n";

    $pdo->beginTransaction();
    $pending = new Attempt();
    php_persistence_example_assert($pending->runByIdentity($pdo, $plan, 'ABC-002', ['label' => 'second renamed']), 'The joined change must match');
    php_persistence_example_assert($pending->settlement()?->operationOutcome === Effect::PendingHost, 'True inside your transaction is pending, not durable');
    php_persistence_example_assert(php_persistence_example_identity_next($pending) === 'host-transaction-active', 'The Host owns the outer end');
    php_persistence_example_assert($labelOf($catalog, 'ABC-002') === 'second', 'Other sessions do not see the pending change');
    $pdo->commit();
    php_persistence_example_assert($labelOf($catalog, 'ABC-002') === 'second renamed' && $labelOf($catalog, 'ABC-001') === 'renamed', 'The Host commit made it durable');
    echo "Boundary -> inside the caller's transaction the same call joined it; the caller's commit made it durable\n";

    // Failure: a duplicate label violates a unique key inside the UPDATE.
    $pdo->beginTransaction();
    $failing = new Attempt();
    $original = null;
    try {
        $failing->runByIdentity($pdo, $plan, 'ABC-002', ['label' => 'renamed']);
    } catch (PDOException $original) {
        // Read the receipt before any other SQL on this PDO. The first throwable is kept untouched.
    }
    php_persistence_example_assert($original instanceof PDOException, 'The original driver failure escapes unchanged');
    $receipt = $failing->settlement();
    php_persistence_example_assert(
        $receipt?->operationOutcome === Effect::LocalUndone && $receipt->failureStage === Stage::Update && $receipt->driverCode === 1062,
        'Only this operation was undone, and the stage and engine code are kept',
    );
    php_persistence_example_assert(php_persistence_example_identity_next($failing) === 'host-transaction-active', 'The Host transaction is still active and only the Host ends it');
    $pdo->rollBack();
    php_persistence_example_assert($labelOf($catalog, 'ABC-002') === 'second renamed', 'The Host ended its own transaction and nothing of the failed call remains');
    echo "Failure -> the driver exception escaped, the receipt named the stage and code, and the Host ended its own transaction\n";

    // ---- Professional: composite identity with explicit ownership --------------------------------------------------
    $composite = new SafeMatchedIdentityMutationPlan(
        schema: $schema,
        table: $tenants,
        keyColumns: ['tenant_id' => Domain::integer(0, '18446744073709551615'), 'code' => Domain::text()],
        writableColumns: ['label'],
    );

    $owned = new Attempt();
    php_persistence_example_assert($owned->runByIdentity($pdo, $composite, ['code' => 'ABC-001', 'tenant_id' => 43], ['label' => 'tenant 43'], Ownership::Owned), 'The identity may be given in any order');
    php_persistence_example_assert(php_persistence_example_identity_next($owned) === 'idle-confirmed', 'Explicit Owned on an idle session is confirmed');
    php_persistence_example_assert(
        $labelOf($tenants, 'ABC-001', 43) === 'tenant 43' && $labelOf($tenants, 'ABC-001', 42) === 'a' && $labelOf($tenants, 'ABC-002', 42) === 'b',
        'Only the full key (43, ABC-001) changed: the same code of another tenant and the neighbour are untouched',
    );

    $pdo->beginTransaction();
    $joined = new Attempt();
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
    $mismatch = new Attempt();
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
} finally {
    // Release the fixture's variable before the observer drops its tables. An application must isolate a
    // retired connection and all its aliases. A failing cleanup must not bury the first error in flight.
    unset($pdo);
    foreach ([$catalog, $tenants] as $table) {
        try {
            $observer->exec("DROP TABLE IF EXISTS $table");
        } catch (Throwable $cleanup) {
            fwrite(STDERR, 'Fixture cleanup failed: ' . $cleanup->getMessage() . "\n");
        }
    }
}

echo "SAFE MATCHED IDENTITY MUTATION EXAMPLE OK\n";
