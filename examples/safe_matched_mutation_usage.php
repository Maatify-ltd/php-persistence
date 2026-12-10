<?php

declare(strict_types=1);

/**
 * Safe matched mutation (integer key). This copy creates its attempts with
 * PdoSafeMatchedMutationAttempt::withLifecycleFailures(), added in 1.2.0 and absent from 1.1.0: run it from a
 * source checkout, a candidate build, or the installed 1.2.0 package once it is published. A Stable 1.1.0 consumer
 * uses the published `new PdoSafeMatchedMutationAttempt()` (same behavior, LogicException lifecycle refusal) and
 * the example of its tag.
 */

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/_bootstrap.php';

$schema = php_persistence_example_env('PHP_PERSISTENCE_IT_DATABASE');
$table = php_persistence_example_table_name('matched');
$plan = new SafeMatchedMutationPlan($schema, $table, 'catalog_id', ['label']);
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_TIMEOUT => 5,
    Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
    Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => true,
];
$pdo = new PDO(
    'mysql:host=' . php_persistence_example_env('PHP_PERSISTENCE_IT_HOST')
        . ';port=' . php_persistence_example_env('PHP_PERSISTENCE_IT_PORT') . ';dbname=' . $schema,
    php_persistence_example_env('PHP_PERSISTENCE_IT_USER'),
    php_persistence_example_env('PHP_PERSISTENCE_IT_PASSWORD'),
    $options,
);
$observer = php_persistence_example_connect();
$observer->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$observer->exec("CREATE TABLE $table (id INT PRIMARY KEY, catalog_id INT NOT NULL UNIQUE, label VARCHAR(32) NOT NULL) ENGINE=InnoDB");

$exampleFailure = null;
try {
    $observer->exec("INSERT INTO $table VALUES (1, 42, 'original')");
    echo "Input -> catalog 42 already has the requested label; catalog 99 is absent\n";
    $unchanged = Attempt::withLifecycleFailures();
    php_persistence_example_assert($unchanged->run($pdo, $plan, 42, ['label' => 'original'], Ownership::Owned), 'Existing unchanged label must match');
    php_persistence_example_assert($unchanged->settlement()?->disposition === Disposition::IdleConfirmed, 'Owned result must leave a confirmed idle PDO');
    $absent = Attempt::withLifecycleFailures();
    php_persistence_example_assert(!$absent->run($pdo, $plan, 99, ['label' => 'unused'], Ownership::Owned), 'Absent target must not match');
    php_persistence_example_assert($absent->settlement()?->operationOutcome === Effect::NoMatch, 'Absence must carry its own evidence');
    echo "Result -> an unchanged target returned true and a missing target returned false\n";

    $pdo->beginTransaction();
    $pdo->exec("INSERT INTO $table VALUES (2, 43, 'caller')");
    $pending = Attempt::withLifecycleFailures();
    php_persistence_example_assert($pending->run($pdo, $plan, 42, ['label' => 'updated'], Ownership::JoinHost), 'Joined change must match');
    php_persistence_example_assert($pending->settlement()?->operationOutcome === Effect::PendingHost, 'Joined success is pending the caller');
    php_persistence_example_assert($pending->settlement()?->disposition === Disposition::HostActiveConfirmed, 'Host transaction must stay active');
    $before = php_persistence_example_require_statement($observer->query("SELECT label FROM $table ORDER BY id"), 'Cannot observe pending changes');
    php_persistence_example_assert($before->fetchAll(PDO::FETCH_COLUMN) === ['original'] && $before->closeCursor(), 'Observer must not see the pending writes');
    $pdo->rollBack();
    $after = php_persistence_example_require_statement($observer->query("SELECT label FROM $table ORDER BY id"), 'Cannot observe rollback');
    php_persistence_example_assert($after->fetchAll(PDO::FETCH_COLUMN) === ['original'] && $after->closeCursor(), 'Host rollback must undo both writes');
    echo "Boundary -> the caller retained ownership and rolled back both writes\n";
} catch (Throwable $caught) {
    $exampleFailure = $caught;

    throw $caught;
} finally {
    // Release the fixture's variable before the observer drops its table.
    // An application must isolate a retired connection and all its aliases. A cleanup failure never replaces the first failure.
    unset($pdo);
    php_persistence_example_drop_fixture(static fn(): int|false => $observer->exec("DROP TABLE IF EXISTS $table"), $exampleFailure);
}

echo "SAFE MATCHED MUTATION EXAMPLE OK\n";
