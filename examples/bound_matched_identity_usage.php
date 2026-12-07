<?php

declare(strict_types=1);

/**
 * Basic bound matched identity mutation: configure one owner per connection and one plan, then create a fresh
 * attempt per operation. Unreleased: available from this candidate only, not from tagged 1.1.0.
 * The Host owns this disposable example connection, its SQL mode, its serialized use and its disposal; the library
 * never changes a setting. Owned only: a connection with an active transaction is refused, not joined.
 * Read the receipt before any later SQL. A failed or retired attempt grants no permission for outer cleanup or retry.
 */
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/_bootstrap.php';

$table = php_persistence_example_table_name('bound_identity');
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
$receipt = null;
try {
    php_persistence_example_assert($observer->exec("CREATE TABLE $table (id INT PRIMARY KEY,v TINYINT NOT NULL) ENGINE=InnoDB") !== false, 'Fixture CREATE must be acknowledged');
    $created = true;
    php_persistence_example_assert($observer->exec("INSERT INTO $table VALUES(1,7),(2,7)") !== false, 'Fixture INSERT must be acknowledged');
    $scalar = static function (PDO $connection, string $sql): string {
        $statement = php_persistence_example_require_statement($connection->query($sql), 'Fixture query failed');
        $value = php_persistence_example_to_string($statement->fetchColumn());
        php_persistence_example_assert($statement->closeCursor(), 'Fixture cursor release must be acknowledged');

        return $value;
    };

    // Compose once: the owner registers this exact PDO (memory only, no SQL, no setting change) and the plan is reusable.
    $owner = Owner::strictIdentity($pdo);
    $plan = new SafeMatchedIdentityMutationPlan($schema, $table, ['id' => Domain::integer(0, 999)], ['v']);

    // Per operation: a fresh attempt. Even when it throws, read its receipt before considering any other SQL.
    foreach ([[1, 8, true], [999, 9, false]] as [$id, $value, $expected]) {
        $attempt = $owner->newAttempt();
        $first = null;
        $matched = false;
        try {
            $matched = $attempt->runByIdentity($pdo, $plan, $id, ['v' => $value]);
        } catch (Throwable $caught) {
            $first = $caught;
        }
        $receipt = $attempt->settlement();
        if ($first !== null) {
            // NoAccess grants no authority; DiscardRequired retires the connection and $owner->isStopped() turns true.
            // Neither is a retry signal. This fixture owns the connection: the outer failure path disposes of it,
            // without any SQL on this PDO.
            throw $first;
        }
        php_persistence_example_assert($receipt?->disposition === Disposition::IdleConfirmed, 'The operation must finish on a confirmed idle session');
        php_persistence_example_assert($matched === $expected, 'The matched result must follow the identity');
        php_persistence_example_assert(!$owner->isStopped(), 'A confirmed idle handback leaves the owner usable');
    }
    php_persistence_example_assert($scalar($observer, "SELECT v FROM $table WHERE id=1") === '8', 'The observer sees the durable write');
    php_persistence_example_assert($scalar($observer, "SELECT COUNT(*) FROM $table WHERE id=999") === '0', 'The missing identity stays absent');
    echo "Bound identity: owner configured once, a fresh attempt per operation, confirmed idle handback, no settings changed by the library.\n";
} catch (Throwable $caught) {
    $failure = $caught;
    throw $caught;
} finally {
    // The first Throwable is never replaced. DDL runs only when the last receipt confirmed an idle session, or when
    // no failure is in flight: after any unsettled end an unset() proves no session end (the Throwable's trace may
    // still reference the PDO), and sending DDL could wait on an open transaction. In that case the fixture is left
    // to the disposable environment's lifecycle and the outer path sends no SQL on the stopped PDO.
    $idle = $failure === null || $receipt?->disposition === Disposition::IdleConfirmed;
    unset($owner, $attempt, $pdo);
    if ($created && $idle) {
        php_persistence_example_drop_fixture(static fn(): int|false => $observer->exec("DROP TABLE $table"), $failure);
    } elseif ($created) {
        fwrite(STDERR, "Fixture $table left for the disposable environment: the session end was not confirmed.\n");
    }
}
