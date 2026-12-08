<?php

declare(strict_types=1);

/**
 * Resource scopes around bound matched mutations and trusted Host work. Unreleased: available from this candidate only,
 * not from tagged 1.1.0. The Host owns this disposable example connection, its SQL mode, its serialized use and its
 * disposal; the library never changes a setting. The named lock stands in for any Host resource that must be held
 * across several operations: only the Host's own trusted callbacks acquire and release it, never the library.
 *
 * Basic use: `$owner->scope(...)` holds one resource lease (never a transaction). Each attempt inside it is still
 * Owned: its true is committed by its own end. Professional use: a scope inside `$owner->newTransaction()->run(...)`
 * joins that root; a true is pending until the root's single confirmed commit.
 *
 * Failure: report the exact primary with `stopAfterCompositeFailure($first, $cleanup)`. The cleanup closure is called
 * at most once, only when the library itself proves the failure qualified; the resource is stopped afterwards in every
 * case. The exact primary is then rethrown unchanged, never replaced by a cleanup failure, and no SQL is sent on the
 * stopped connection: it is disposed of by its real owner.
 */
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum as Outcome;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/_bootstrap.php';

$table = php_persistence_example_table_name('resource_scope');
$lock = 'example_lock_' . $table;
$schema = php_persistence_example_env('PHP_PERSISTENCE_IT_DATABASE');
$connect = static fn(): PDO => new PDO(
    'mysql:host=' . php_persistence_example_env('PHP_PERSISTENCE_IT_HOST') . ';port=' . php_persistence_example_env('PHP_PERSISTENCE_IT_PORT') . ';dbname=' . $schema,
    php_persistence_example_env('PHP_PERSISTENCE_IT_USER'),
    php_persistence_example_env('PHP_PERSISTENCE_IT_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false],
);
// The Host's trusted resource call: an affirmative result and a confirmed cursor close, or a genuine throw.
$lockCall = static function (PDO $raw, string $sql): void {
    $statement = php_persistence_example_require_statement($raw->query($sql), 'The lock call was not acknowledged');
    $result = php_persistence_example_to_string($statement->fetchColumn());
    php_persistence_example_assert($statement->closeCursor() && $result === '1', 'The lock call must be affirmative');
};
$observer = php_persistence_example_connect();
$created = false;
$failure = null;
$stopped = false;
try {
    php_persistence_example_assert($observer->exec("CREATE TABLE $table (id INT PRIMARY KEY,v TINYINT NOT NULL,u INT NOT NULL,UNIQUE KEY uq (u)) ENGINE=InnoDB") !== false, 'Fixture CREATE must be acknowledged');
    $created = true;
    php_persistence_example_assert($observer->exec("INSERT INTO $table VALUES(1,7,10),(2,7,20)") !== false, 'Fixture INSERT must be acknowledged');
    $scalar = static function (PDO $connection, string $sql): string {
        $statement = php_persistence_example_require_statement($connection->query($sql), 'Fixture query failed');
        $value = php_persistence_example_to_string($statement->fetchColumn());
        php_persistence_example_assert($statement->closeCursor(), 'Fixture cursor release must be acknowledged');

        return $value;
    };
    $plan = new SafeMatchedIdentityMutationPlan($schema, $table, ['id' => Domain::integer(0, 999)], ['v', 'u']);

    // Basic use: the lock is held across an Owned operation and released by the Host before the scope ends.
    $pdo = $connect();
    $owner = Owner::strictIdentity($pdo);
    $changed = $owner->scope(static function (Owner $scope) use ($pdo, $plan, $lock, $lockCall): bool {
        $scope->hostWork(static fn(PDO $raw) => $lockCall($raw, "SELECT GET_LOCK('$lock', 0)"));
        $changed = $scope->newAttempt()->runByIdentity($pdo, $plan, 1, ['v' => 8]);
        $scope->hostWork(static fn(PDO $raw) => $lockCall($raw, "SELECT RELEASE_LOCK('$lock')"));

        return $changed;
    });
    php_persistence_example_assert($changed === true && $scalar($observer, "SELECT v FROM $table WHERE id=1") === '8', 'A Basic true is committed by its own end');

    // Professional use: the scope joins the root; the write is pending until the root's one confirmed commit.
    $root = $owner->newTransaction();
    $root->run(static fn(Owner $context): bool => $context->scope(static function (Owner $scope) use ($pdo, $plan, $lock, $lockCall): bool {
        $scope->hostWork(static fn(PDO $raw) => $lockCall($raw, "SELECT GET_LOCK('$lock', 0)"));
        $changed = $scope->newAttempt()->runByIdentity($pdo, $plan, 2, ['v' => 9]);
        $scope->hostWork(static fn(PDO $raw) => $lockCall($raw, "SELECT RELEASE_LOCK('$lock')"));

        return $changed;
    }));
    php_persistence_example_assert($root->transactionOutcome() === Outcome::Committed && $scalar($observer, "SELECT v FROM $table WHERE id=2") === '9', 'The root committed the joined write once');

    // Failure: a rejected operation is reported with a trusted release; the library decides whether it may run.
    $first = null;
    try {
        $owner->scope(static function (Owner $scope) use ($pdo, $plan, $lock, $lockCall): void {
            $scope->hostWork(static fn(PDO $raw) => $lockCall($raw, "SELECT GET_LOCK('$lock', 0)"));
            try {
                $scope->newAttempt()->runByIdentity($pdo, $plan, 2, ['u' => 10]); // The unique key rejects it.
            } catch (Throwable $primary) {
                // Called at most once, only when qualified; the resource is stopped afterwards in every case.
                $scope->stopAfterCompositeFailure($primary, static fn() => $lockCall($pdo, "SELECT RELEASE_LOCK('$lock')"));

                throw $primary; // The exact primary, never replaced.
            }
        });
    } catch (PDOException $caught) {
        // The known primary: the exact, unwrapped duplicate-key failure of the rejected operation. Any other Throwable
        // is not interpreted here and propagates unchanged.
        $first = $caught;
    }
    php_persistence_example_assert($first !== null && $owner->isStopped(), 'The composite stop is sticky');
    php_persistence_example_assert($scalar($observer, "SELECT IS_FREE_LOCK('$lock')") === '1', 'The qualified cleanup released the lock');
    php_persistence_example_assert($scalar($observer, "SELECT u FROM $table WHERE id=2") === '20', 'The rejected write left no trace');
    echo "Resource scopes: Basic Owned commit under a held Host lock, one root commit for a joined scope, one qualified release then a sticky stop.\n";
} catch (Throwable $caught) {
    $failure = $caught;
    throw $caught;
} finally {
    // No SQL is ever sent on a stopped connection: it is only released by its owner. The fixture is dropped through the
    // independent observer only on a completed run; after any failure the Host session's end is not proven (a Throwable
    // trace may still reference the PDO), so the fixture is left to the disposable environment.
    unset($owner, $root, $first, $pdo);
    if ($created && $failure === null) {
        php_persistence_example_drop_fixture(static fn(): int|false => $observer->exec("DROP TABLE $table"), $failure);
    } elseif ($created) {
        fwrite(STDERR, "Fixture $table left for the disposable environment: the session end was not confirmed.\n");
    }
}
