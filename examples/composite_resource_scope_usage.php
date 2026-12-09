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
 * stopped connection: it is disposed of by its real owner. The expected failure is recognized only as the exact first
 * Throwable of the tracked operation with its same receipt from `failureOf()`, a verified duplicate key (E1), a
 * confirmed rollback and idle end, a stopped owner, an affirmative acquisition and exactly one completed affirmative
 * release, never by its class; anything else, a failed release included, propagates as the exact escaping Throwable.
 *
 * Teardown: the Host session id is read before any fixture work. The fixture is dropped only after a completed run
 * and an independent observer's positive proof that exactly this session ended; otherwise it is left to the
 * disposable environment and a completed run fails, without ever replacing a failure already in flight. The success
 * line is printed only after that verified teardown.
 */
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum as Outcome;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt as Attempt;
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
$session = null;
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
    $session = php_persistence_example_session_id($pdo); // Exactly the session the teardown must see ended.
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
    $track = new class {
        public bool $acquired = false;
        public ?Attempt $attempt = null;
        public ?Throwable $first = null;
        public int $releases = 0;
        public bool $released = false;
    };
    try {
        $owner->scope(static function (Owner $scope) use ($pdo, $plan, $lock, $lockCall, $track): void {
            $scope->hostWork(static fn(PDO $raw) => $lockCall($raw, "SELECT GET_LOCK('$lock', 0)"));
            $track->acquired = true; // Only after the trusted acquisition proved an affirmative result.
            $track->attempt = $scope->newAttempt();
            try {
                $track->attempt->runByIdentity($pdo, $plan, 2, ['u' => 10]); // The unique key rejects it.
            } catch (Throwable $primary) {
                $track->first = $primary;
                // Called at most once, only when qualified; the resource is stopped afterwards in every case.
                $scope->stopAfterCompositeFailure($primary, static function () use ($pdo, $lock, $lockCall, $track): void {
                    ++$track->releases;
                    $lockCall($pdo, "SELECT RELEASE_LOCK('$lock')"); // Throws unless affirmative with its cursor closed.
                    $track->released = true; // Only after the trusted release completed.
                });

                throw $primary; // The exact primary, never replaced.
            }
        });
        php_persistence_example_assert(false, 'The rejected operation must fail');
    } catch (Throwable $escaped) {
        // Only the fully proven expected failure is handled here. Anything else (an acquisition, admission or proof
        // failure, another failure, missing evidence, a failed or unfinished release) propagates as the exact Throwable.
        $rejected = $track->attempt;
        $evidence = $rejected === null || $track->first === null ? null : $owner->failureOf($rejected, $track->first);
        if (!php_persistence_example_composite_failure_expected($escaped, $track->first, $evidence, $rejected?->settlement(), $owner->isStopped(), $track->acquired, $track->releases, $track->released)) {
            throw $escaped;
        }
    }
    unset($escaped);
    php_persistence_example_assert($scalar($observer, "SELECT IS_FREE_LOCK('$lock')") === '1', 'The qualified cleanup released the lock');
    php_persistence_example_assert($scalar($observer, "SELECT u FROM $table WHERE id=2") === '20', 'The rejected write left no trace');
} catch (Throwable $caught) {
    $failure = $caught;
    throw $caught;
} finally {
    // No SQL is ever sent on a stopped connection: it is only released by its owner. Every reference to the Host PDO is
    // released first (the tracked Throwable's trace may hold it). The fixture is dropped through the independent
    // observer only on a completed run whose Host session is positively proven ended; otherwise it is left to the
    // disposable environment, and a completed run fails without replacing a failure already in flight.
    unset($owner, $root, $track, $rejected, $evidence, $pdo, $connect);
    gc_collect_cycles();
    if ($created && $failure === null && $session !== null && php_persistence_example_session_ended($observer, $session)) {
        php_persistence_example_drop_fixture(static fn(): int|false => $observer->exec("DROP TABLE $table"), $failure);
    } elseif ($created) {
        fwrite(STDERR, "Fixture $table left for the disposable environment: the session end was not confirmed.\n");
        if ($failure === null) {
            throw new RuntimeException('The Host session end was not proven; the fixture was left in place.');
        }
    }
}
// Reached only after the verified teardown dropped the fixture.
echo "Resource scopes: Basic Owned commit under a held Host lock, one root commit for a joined scope, one qualified release then a sticky stop.\n";
