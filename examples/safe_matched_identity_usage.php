<?php

declare(strict_types=1);

/**
 * Matched mutation by a complete unique identity against a disposable database. Unreleased: this
 * capability is in the current source candidate, not in the tagged 1.0.0 release.
 *
 * Basic: register a trusted plan once, then pass only the PDO, the identity and the changed values.
 * The ownership is chosen from the connection's proven state: an idle session with autocommit enabled
 * is Owned and the change is durable when the call returns; inside your own transaction it is JoinHost
 * and the change is only pending in that transaction until you end it. After every return or throw,
 * read the receipt before any other SQL on the PDO and take the Host action its disposition names.
 *
 * Professional: the same call with a composite identity and an explicit ownership. An explicit mode that
 * does not match the state is refused and never falls back.
 *
 * The attempt does not retire a PDO and does not send outer cleanup. Do not wrap it in a runner that
 * does. In a Composer project, copy this file and _bootstrap.php to examples/ and run it there.
 */
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/_bootstrap.php';

/**
 * What to do with the PDO after an attempt, from the receipt alone.
 *
 * @return 'continue'|'host-decides'|'stop'
 */
function php_persistence_example_identity_action(Attempt $attempt): string
{
    $disposition = $attempt->settlement()?->disposition;

    return match ($disposition) {
        // Owned finished and the idle session is confirmed. Nothing is pending.
        Disposition::IdleConfirmed => 'continue',
        // Your transaction is still active and the change in it is pending. You end it.
        Disposition::HostActiveConfirmed => 'host-decides',
        // This attempt had no authority over the connection: nothing was started.
        Disposition::NoAccess => 'continue',
        // Stop every alias of this PDO, reconcile the database outcome and retire the connection.
        default => 'stop',
    };
}

$schema = php_persistence_example_env('PHP_PERSISTENCE_IT_DATABASE');
$table = php_persistence_example_table_name('identity');
$pdo = new PDO(
    'mysql:host=' . php_persistence_example_env('PHP_PERSISTENCE_IT_HOST')
        . ';port=' . php_persistence_example_env('PHP_PERSISTENCE_IT_PORT') . ';dbname=' . $schema . ';charset=utf8mb4',
    php_persistence_example_env('PHP_PERSISTENCE_IT_USER'),
    php_persistence_example_env('PHP_PERSISTENCE_IT_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5],
);
$observer = php_persistence_example_connect();
$observer->exec("CREATE TABLE $table (tenant_id BIGINT UNSIGNED NOT NULL, code VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, label VARCHAR(32) NOT NULL, is_active TINYINT NOT NULL DEFAULT 0, PRIMARY KEY (tenant_id, code), UNIQUE KEY uq_label (label)) ENGINE=InnoDB");

$labelOf = static function (string $code) use ($observer, $table): string {
    $statement = php_persistence_example_require_statement($observer->prepare("SELECT label FROM $table WHERE code = ?"), 'Cannot prepare the observer read');
    $statement->execute([$code]);

    return php_persistence_example_to_string($statement->fetchColumn());
};

try {
    $observer->exec("INSERT INTO $table (tenant_id, code, label) VALUES (42, 'ABC-001', 'original'), (42, 'ABC-002', 'second'), (43, 'ABC-001', 'other tenant')");

    // ---- Basic: one trusted plan, then only the identity and the changed values -------------------------------------
    echo "Input -> a plan registered once for the table; identity 'ABC-001' for tenant 42\n";
    $plan = new SafeMatchedIdentityMutationPlan(
        schema: $schema,
        table: $table,
        keyColumns: ['tenant_id' => Domain::integer(0, '18446744073709551615'), 'code' => Domain::text()],
        writableColumns: ['label', 'is_active'],
    );

    $durable = new Attempt();
    php_persistence_example_assert($durable->runByIdentity($pdo, $plan, ['tenant_id' => 42, 'code' => 'ABC-001'], ['label' => 'renamed', 'is_active' => true]), 'The identity must match');
    php_persistence_example_assert(php_persistence_example_identity_action($durable) === 'continue', 'An idle session ends Owned and confirmed');
    php_persistence_example_assert($labelOf('ABC-001') === 'renamed' || $labelOf('ABC-001') === 'other tenant', 'The change is durable for every other session');
    $absent = new Attempt();
    php_persistence_example_assert(!$absent->runByIdentity($pdo, $plan, ['tenant_id' => 42, 'code' => 'MISSING'], ['label' => 'unused']), 'A missing identity returns false');
    php_persistence_example_assert($absent->settlement()?->operationOutcome === Effect::NoMatch, 'Absence carries its own evidence, it is not a failure');
    echo "Result -> idle session: Owned, durable; an unknown identity returned false and changed nothing\n";

    $pdo->beginTransaction();
    $pdo->exec("UPDATE $table SET is_active = 1 WHERE tenant_id = 42 AND code = 'ABC-002'");
    $pending = new Attempt();
    php_persistence_example_assert($pending->runByIdentity($pdo, $plan, ['tenant_id' => 42, 'code' => 'ABC-002'], ['label' => 'second renamed']), 'The joined change must match');
    php_persistence_example_assert($pending->settlement()?->operationOutcome === Effect::PendingHost, 'True inside your transaction is pending, not durable');
    php_persistence_example_assert(php_persistence_example_identity_action($pending) === 'host-decides', 'The Host owns the outer end');
    php_persistence_example_assert($labelOf('ABC-002') === 'second', 'Other sessions do not see the pending change');
    $pdo->commit();
    php_persistence_example_assert($labelOf('ABC-002') === 'second renamed', 'The Host commit made it durable');
    echo "Boundary -> inside the caller's transaction the same call was JoinHost; the caller's commit made it durable\n";

    // Failure: the same actionable path. A duplicate label violates a unique key inside the UPDATE.
    $pdo->beginTransaction();
    $pdo->exec("UPDATE $table SET is_active = 1 WHERE tenant_id = 43 AND code = 'ABC-001'");
    $failing = new Attempt();
    $original = null;
    try {
        $failing->runByIdentity($pdo, $plan, ['tenant_id' => 42, 'code' => 'ABC-002'], ['label' => 'renamed']);
    } catch (PDOException $original) {
        // Take the Host action before any other SQL on this PDO.
    }
    php_persistence_example_assert($original instanceof PDOException, 'The original driver failure escapes unchanged');
    $receipt = $failing->settlement();
    php_persistence_example_assert($receipt?->operationOutcome === Effect::LocalUndone && $receipt->driverCode === 1062, 'Only this operation was undone, and the engine code is kept');
    php_persistence_example_assert(php_persistence_example_identity_action($failing) === 'host-decides', 'The Host transaction is still active and the Host decides');
    $pdo->rollBack();
    php_persistence_example_assert($labelOf('ABC-002') === 'second renamed', 'The Host rolled back its own work after the failure');
    echo "Failure -> the driver exception escaped, the receipt named the stage and code, and the Host ended its own transaction\n";

    // ---- Professional: explicit ownership with a composite identity -------------------------------------------------
    $explicit = new Attempt();
    php_persistence_example_assert($explicit->runByIdentity($pdo, $plan, ['code' => 'ABC-001', 'tenant_id' => 43], ['label' => 'tenant 43'], Ownership::Owned), 'The identity may be given in any order');
    php_persistence_example_assert($labelOf('ABC-001') === 'renamed' || $labelOf('ABC-001') === 'tenant 43', 'Explicit Owned committed');

    $pdo->beginTransaction();
    $mismatch = new Attempt();
    $refused = null;
    try {
        $mismatch->runByIdentity($pdo, $plan, ['tenant_id' => 42, 'code' => 'ABC-001'], ['label' => 'never'], Ownership::Owned);
    } catch (InvalidTransactionConfigurationException $refused) {
        // An explicit mode that does not match the state is refused, and nothing was started.
    }
    php_persistence_example_assert($refused instanceof InvalidTransactionConfigurationException, 'Explicit Owned inside a Host transaction is refused');
    php_persistence_example_assert($mismatch->settlement()?->disposition === Disposition::NoAccess, 'A refusal grants no authority and sends no work');
    php_persistence_example_assert($pdo->inTransaction(), 'The Host transaction is untouched');
    $pdo->rollBack();
    echo "Professional -> a composite identity in any key order, an explicit ownership, and a mismatch refused with no fallback\n";
} finally {
    // Release the fixture's variable before the observer drops its table.
    // An application must isolate a retired connection and all its aliases.
    unset($pdo);
    $observer->exec("DROP TABLE IF EXISTS $table");
}

echo "SAFE MATCHED IDENTITY MUTATION EXAMPLE OK\n";
