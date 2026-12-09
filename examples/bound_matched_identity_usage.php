<?php

declare(strict_types=1);

/**
 * Basic bound matched identity mutation: configure one owner per connection and one plan, then create a fresh
 * attempt per operation. Unreleased: available from this candidate only, not from tagged 1.1.0.
 * The Host owns this disposable example connection, its SQL mode, its serialized use and its disposal; the library
 * never changes a setting. Basic, outside a root: Owned only; a connection with an active transaction is refused, not joined.
 * Read the receipt before any later SQL. A failed or retired attempt grants no permission for outer cleanup or retry.
 * After a failure, `$owner->failureOf($attempt, $first)` returns evidence about that exact first Throwable: where it
 * occurred and, for the intended UPDATE, whether a duplicate key was verified. It is evidence, never authority: this
 * example only classifies and conservatively rethrows anything it cannot verify. It performs no domain conversion.
 * An integer identifier from an untrusted source goes to `runByIntegerLookup()`: one call for every canonical integer of
 * the BIGINT envelope. Outside the declared range the same locked read runs and an empty read is an ordinary absence;
 * malformed input is still refused, and a row returned there contradicts the declaration and is refused, never matched.
 */
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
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
    php_persistence_example_assert($observer->exec("CREATE TABLE $table (id INT UNSIGNED NOT NULL PRIMARY KEY,v TINYINT NOT NULL,u INT NOT NULL,UNIQUE KEY uq (u)) ENGINE=InnoDB") !== false, 'Fixture CREATE must be acknowledged');
    $created = true;
    php_persistence_example_assert($observer->exec("INSERT INTO $table VALUES(1,7,10),(2,7,20)") !== false, 'Fixture INSERT must be acknowledged');
    $scalar = static function (PDO $connection, string $sql): string {
        $statement = php_persistence_example_require_statement($connection->query($sql), 'Fixture query failed');
        $value = php_persistence_example_to_string($statement->fetchColumn());
        php_persistence_example_assert($statement->closeCursor(), 'Fixture cursor release must be acknowledged');

        return $value;
    };

    // Compose once: the owner registers this exact PDO (memory only, no SQL, no setting change) and the plan is reusable.
    // The declared range is the reviewed physical domain of the key: INT UNSIGNED holds exactly 0..4294967295.
    $owner = Owner::strictIdentity($pdo);
    $plan = new SafeMatchedIdentityMutationPlan($schema, $table, ['id' => Domain::integer(0, '4294967295')], ['v', 'u']);

    // Per operation: a fresh attempt. Even when it throws, read its receipt before considering any other SQL.
    foreach ([[1, 8, true], [999, 9, false]] as [$id, $value, $expected]) {
        $receipt = null; // Never let an earlier operation's receipt stand for this one.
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
    // An untrusted integer id (a route parameter, for example): no range check of the Host's own is needed. An absent
    // in-range id and an id outside the declared 0..4294967295 range (its maximum + 1, or a negative one) are sent as
    // the same locked read; each returns false only after that read is actually empty and the window settled.
    foreach ([['2', true], [999, false], ['4294967296', false], [-1, false]] as [$id, $expected]) {
        $receipt = null;
        $lookup = $owner->newAttempt();
        $matched = $lookup->runByIntegerLookup($pdo, $plan, $id, ['v' => 6]);
        $receipt = $lookup->settlement();
        php_persistence_example_assert($receipt?->disposition === Disposition::IdleConfirmed && $matched === $expected, 'The lookup must follow the identity');
    }
    // A duplicate key: catch the first Throwable, read its evidence, and rethrow anything that is not verified.
    // Verified here means exactly: the intended UPDATE execute failed with SQLSTATE 23000 and driver code 1062.
    $receipt = null; // Bound to this operation immediately: no earlier receipt may clear the cleanup below.
    $duplicate = $owner->newAttempt();
    $first = null;
    try {
        $duplicate->runByIdentity($pdo, $plan, 1, ['u' => 20]);
    } catch (Throwable $caught) {
        $first = $caught;
    }
    // Read this attempt's receipt on every return or throw, before any classification.
    $receipt = $duplicate->settlement();
    if ($first === null) {
        throw new RuntimeException('The unique key must reject the UPDATE');
    }
    $evidence = $owner->failureOf($duplicate, $first);
    if (
        $receipt?->disposition !== Disposition::IdleConfirmed
        || $evidence === null
        || !$evidence->verifiedTargetExecuteDuplicate
        || $evidence->site !== Site::TargetUpdateExecute
    ) {
        // Conservative: an unsettled end, an unproven origin, another site or another code is not interpreted, and a
        // verified flag is never proof that the connection is usable. The Host decides what to do.
        throw $first;
    }
    // The original Throwable stays raw driver text for the Host to review; the evidence view carries no message.
    php_persistence_example_assert(!$owner->isStopped(), 'The rolled back duplicate leaves the owner usable');
    php_persistence_example_assert($scalar($observer, "SELECT u FROM $table WHERE id=1") === '10', 'The rejected UPDATE changed nothing');
    php_persistence_example_assert($scalar($observer, "SELECT v FROM $table WHERE id=1") === '8', 'The observer sees the durable write');
    php_persistence_example_assert($scalar($observer, "SELECT COUNT(*) FROM $table WHERE id=999") === '0', 'The missing identity stays absent');
    php_persistence_example_assert($scalar($observer, "SELECT v FROM $table WHERE id=2") === '6', 'The in-range lookup wrote its row');
    echo "Bound identity: owner configured once, a fresh attempt per operation, confirmed idle handback, an out-of-range lookup settled as absent, verified duplicate evidence, no settings changed by the library.\n";
} catch (Throwable $caught) {
    $failure = $caught;
    throw $caught;
} finally {
    // The first Throwable is never replaced. DDL runs only when the last receipt confirmed an idle session, or when
    // no failure is in flight: after any unsettled end an unset() proves no session end (the Throwable's trace may
    // still reference the PDO), and sending DDL could wait on an open transaction. In that case the fixture is left
    // to the disposable environment's lifecycle and the outer path sends no SQL on the stopped PDO.
    $idle = $failure === null || $receipt?->disposition === Disposition::IdleConfirmed;
    unset($owner, $attempt, $lookup, $pdo);
    if ($created && $idle) {
        php_persistence_example_drop_fixture(static fn(): int|false => $observer->exec("DROP TABLE $table"), $failure);
    } elseif ($created) {
        fwrite(STDERR, "Fixture $table left for the disposable environment: the session end was not confirmed.\n");
    }
}
