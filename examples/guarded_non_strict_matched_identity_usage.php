<?php

declare(strict_types=1);

/**
 * Opt-in original-mode UPDATE, Basic automatic ownership and Professional explicit JoinHost.
 * The Host owns this disposable example connection and chooses its fixture SQL mode; the library never changes it.
 * Receipt consumption precedes all later SQL. A failed/retired attempt grants no permission for outer cleanup/retry.
 */
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/_bootstrap.php';

$table = php_persistence_example_table_name('guarded_identity');
$schema = php_persistence_example_env('PHP_PERSISTENCE_IT_DATABASE');
$pdo = new PDO(
    'mysql:host=' . php_persistence_example_env('PHP_PERSISTENCE_IT_HOST') . ';port=' . php_persistence_example_env('PHP_PERSISTENCE_IT_PORT') . ';dbname=' . $schema,
    php_persistence_example_env('PHP_PERSISTENCE_IT_USER'),
    php_persistence_example_env('PHP_PERSISTENCE_IT_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false],
);
$observer = php_persistence_example_connect();
$created = false;
$failure = null;
try {
    php_persistence_example_assert($observer->exec("CREATE TABLE $table (id INT PRIMARY KEY,v TINYINT NOT NULL,amount DECIMAL(4,1) NOT NULL) ENGINE=InnoDB") !== false, 'Fixture CREATE must be acknowledged');
    $created = true;
    php_persistence_example_assert($observer->exec("INSERT INTO $table VALUES(1,7,1.0),(2,7,1.0)") !== false, 'Fixture INSERT must be acknowledged');
    // Fixture setup by its Host, not a library prerequisite or a change made by the attempt.
    php_persistence_example_assert($pdo->exec("SET SESSION sql_mode=''") !== false, 'Fixture SQL mode setup must be acknowledged');
    php_persistence_example_assert($pdo->exec('SET SESSION sql_notes=1') !== false, 'Fixture note setup must be acknowledged');
    $plan = new SafeMatchedIdentityMutationPlan($schema, $table, ['id' => Domain::integer(0, 999)], ['v', 'amount']);
    $newAttempt = Attempt::withGuardedNonStrict(...); // Register once; each call below creates an independent attempt.
    $scalar = static function (PDO $connection, string $sql): string {
        $statement = php_persistence_example_require_statement($connection->query($sql), 'Fixture query failed');
        $value = php_persistence_example_to_string($statement->fetchColumn());
        php_persistence_example_assert($statement->closeCursor(), 'Fixture cursor release must be acknowledged');

        return $value;
    };
    // Basic: automatic Owned selection. Even when it throws, consume the receipt before considering any other SQL.
    $basic = $newAttempt();
    $first = null;
    try {
        $matched = $basic->runByIdentity($pdo, $plan, 1, ['v' => 8]);
    } catch (Throwable $caught) {
        $first = $caught;
    }
    $receipt = $basic->settlement();
    if ($first !== null) {
        // NoAccess grants no authority; DiscardRequired means stop every alias. Neither is a generic retry signal.
        // This fixture owns the connection: let the outer failure path dispose it, without SQL on this PDO.
        throw $first;
    }
    php_persistence_example_assert($receipt?->disposition === Disposition::IdleConfirmed, 'The Basic operation must finish on a confirmed idle session');
    php_persistence_example_assert($matched, 'The Basic target matched');
    php_persistence_example_assert($scalar($observer, "SELECT v FROM $table WHERE id=1") === '8', 'The observer sees the durable Basic write');

    // Professional: the caller owns the outer transaction and uses the same engine with explicit ownership.
    php_persistence_example_assert($pdo->beginTransaction(), 'The caller BEGIN must be acknowledged');
    php_persistence_example_assert($pdo->exec("UPDATE $table SET v=91 WHERE id=2") !== false, 'The prior Host write must be acknowledged');
    $pending = $newAttempt();
    $first = null;
    try {
        $pendingMatched = $pending->runByIdentity($pdo, $plan, 1, ['v' => 9], Ownership::JoinHost);
    } catch (Throwable $caught) {
        $first = $caught;
    }
    $receipt = $pending->settlement();
    if ($first !== null) {
        throw $first;
    }
    php_persistence_example_assert($receipt?->disposition === Disposition::HostActiveConfirmed, 'Only confirmed Host ownership permits this fixture to continue');
    php_persistence_example_assert($pendingMatched, 'The Professional target matched');
    php_persistence_example_assert($scalar($pdo, "SELECT v FROM $table WHERE id=1") === '9', 'The caller sees its pending Professional write');
    php_persistence_example_assert($scalar($observer, "SELECT v FROM $table WHERE id=1") === '8', 'The Professional write is pending, not durable');

    // Otherwise valid DECIMAL rounding is counted when sql_notes=1. The opt-in path fails; it does not call it invalid input.
    $counted = $newAttempt();
    $first = null;
    try {
        $counted->runByIdentity($pdo, $plan, 1, ['amount' => '1.25'], Ownership::JoinHost);
    } catch (Throwable $caught) {
        $first = $caught;
    }
    $receipt = $counted->settlement();
    if (!$first instanceof MatchedMutationExecutionException
        || $receipt?->operationOutcome !== Effect::LocalUndone
        || $receipt->disposition !== Disposition::HostActiveConfirmed
        || $receipt->failureStage !== Stage::Update
        || $receipt->sqlState !== null || $receipt->driverCode !== null
    ) {
        throw $first ?? new RuntimeException('Expected the counted write to fail with confirmed local undo');
    }
    // Only the verified continuing Host outcome above permits its owner to end the transaction.
    try {
        php_persistence_example_assert($scalar($pdo, "SELECT v FROM $table WHERE id=2") === '91', 'Prior Host work survives local undo');
        php_persistence_example_assert($scalar($pdo, "SELECT v FROM $table WHERE id=1") === '9', 'The pending target write survives local undo');
        php_persistence_example_assert($scalar($pdo, "SELECT amount FROM $table WHERE id=1") === '1.0', 'The counted rounding did not change the stored amount');
        php_persistence_example_assert($scalar($observer, "SELECT v FROM $table WHERE id=1") === '8', 'The pending target is still invisible to the observer');
        php_persistence_example_assert($scalar($observer, "SELECT amount FROM $table WHERE id=1") === '1.0', 'No rounded amount became durable');
        php_persistence_example_assert($pdo->rollBack(), 'The caller rollback must be acknowledged');
        php_persistence_example_assert($scalar($observer, "SELECT v FROM $table WHERE id=1") === '8', 'Caller rollback undoes the pending write');
        php_persistence_example_assert($scalar($observer, "SELECT v FROM $table WHERE id=2") === '7', 'Caller rollback undoes the prior Host write');
        php_persistence_example_assert($scalar($observer, "SELECT amount FROM $table WHERE id=1") === '1.0', 'The original amount remains after caller rollback');
    } catch (Throwable) {
        fwrite(STDERR, "Post-failure fixture verification or Host end failed; preserving the first operation failure.\n");
        throw $first;
    }
    echo "Guarded identity: Basic durable, Professional pending, counted rounding locally undone; no session changes by the library.\n";
} catch (Throwable $caught) {
    $failure = $caught;
    throw $caught;
} finally {
    unset($pdo); // Remove the fixture's Host alias before independent cleanup; never send blind outer control.
    if ($created) {
        php_persistence_example_drop_fixture(static fn(): int|false => $observer->exec("DROP TABLE $table"), $failure);
    }
}
