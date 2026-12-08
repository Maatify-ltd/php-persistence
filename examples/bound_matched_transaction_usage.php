<?php

declare(strict_types=1);

/**
 * Bound matched identity mutations under one root transaction. Unreleased: available from this candidate only, not
 * from tagged 1.1.0. The Host owns this disposable example connection, its SQL mode, its serialized use and its
 * disposal; the library never changes a setting.
 *
 * Simple use: a fresh root per unit of work from the one owner of the connection, and ordinary attempts inside it.
 * Meaning of the results: inside the root an attempt that returns true is PENDING in the root transaction, not
 * committed. The server's actual COMMIT makes it durable; the library acknowledges it only for a confirmed COMMIT,
 * and `$root->transactionOutcome()` reports `Committed` at that point (an unacknowledged end is `Unknown`, which is
 * not proof of a rollback). A false or null payload is not a rollback command; throw to request a rollback, which
 * is never guaranteed.
 *
 * Professional use: bind the receipt to each current root, read `$root->settlement()` after every return or throw
 * before classifying anything, and never run cleanup or DDL on a connection whose own receipt does not confirm an
 * idle session with no host action. `failureOf()` maps the exact first Throwable of this root to its receipt and is
 * evidence, never authority: this example consumes only its one known rejection object, and rethrows any other
 * Throwable (including another DomainException) unchanged. It performs no domain conversion.
 */
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptConnectionObservationEnum as Observation;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum as HostAction;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum as Outcome;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/_bootstrap.php';

$table = php_persistence_example_table_name('bound_root');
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
$owner = null;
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

    $owner = Owner::strictIdentity($pdo);
    $plan = new SafeMatchedIdentityMutationPlan($schema, $table, ['id' => Domain::integer(0, 999)], ['v']);

    // Simple use: both children's writes belong to one root transaction. They commit together when the root's commit is
    // confirmed, or a thrown failure requests that the root rolls them back together. A false child result is not a
    // rollback command: successful child work can commit despite a false payload once the root's own commit is confirmed,
    // so a unit that needs every row to match must be rejected explicitly by throwing.
    $receipt = null; // Bound to this root immediately: no earlier receipt may clear the cleanup below.
    $pendingInside = null;
    $changed = false;
    $first = null;
    $root = $owner->newTransaction();
    try {
        $changed = $root->run(static function (Owner $context) use ($pdo, $plan, $observer, $scalar, $table, &$pendingInside): bool {
            $one = $context->newAttempt()->runByIdentity($pdo, $plan, 1, ['v' => 8]);
            $second = $context->newAttempt()->runByIdentity($pdo, $plan, 2, ['v' => 9]);
            // True means pending in the root transaction: another connection still sees the old value.
            $pendingInside = $scalar($observer, "SELECT v FROM $table WHERE id=1");

            return $one && $second;
        });
    } catch (Throwable $caught) {
        $first = $caught;
    }
    // Read this root's receipt on every return or throw, before anything is classified.
    $receipt = $root->settlement();
    if ($first !== null) {
        // Not interpreted here: the exact first Throwable propagates unchanged and cleanup follows only this receipt.
        throw $first;
    }
    php_persistence_example_assert($changed === true && $pendingInside === '7', 'A child result is pending, not committed, until the root commits');
    php_persistence_example_assert($receipt?->transactionOutcome === Outcome::Committed && $receipt->connectionObservation === Observation::IdleObserved, 'The root receipt confirms the commit and an idle session');
    php_persistence_example_assert($scalar($observer, "SELECT v FROM $table WHERE id=2") === '9', 'The observer sees both durable writes');

    // Professional use: a failure thrown inside the unit of work requests a rollback of every child; only this root's
    // own receipt proves that it happened. The intended rejection is a known exact object, consumed only when that
    // receipt proves the settled case. Anything else is rethrown.
    $receipt = null; // Never let the receipt of the root above stand for this one.
    $rejection = new DomainException('the unit of work is rejected');
    $root = $owner->newTransaction();
    $first = null;
    try {
        $root->run(static function (Owner $context) use ($pdo, $plan, $rejection): bool {
            // The business rule rejects a unit of work that matched its row: the known object is thrown, never rebuilt.
            if ($context->newAttempt()->runByIdentity($pdo, $plan, 1, ['v' => 1])) {
                throw $rejection;
            }

            return false;
        });
    } catch (Throwable $caught) {
        $first = $caught;
    }
    // Read this root's receipt on every return or throw, before any classification.
    $receipt = $root->settlement();
    if ($first === null) {
        // A normal return invents no first Throwable; the example itself fails.
        throw new RuntimeException('The unit of work must be rejected');
    }
    if (
        $first !== $rejection
        || $receipt === null
        || $receipt !== $root->failureOf($first)
        || $receipt->transactionOutcome !== Outcome::RolledBack
        || $receipt->connectionObservation !== Observation::IdleObserved
        || $receipt->hostAction !== HostAction::None
        || $owner->isStopped()
    ) {
        // Conservative: another Throwable, a same-type twin, a missing or mismatched receipt, an unconfirmed rollback
        // or a stopped owner is not interpreted. The Host decides; the exact object is never replaced.
        throw $first;
    }
    php_persistence_example_assert($scalar($observer, "SELECT v FROM $table WHERE id=1") === '8', 'The rolled back unit changed nothing');
    echo "Bound root: children pending until one confirmed commit, rollback on the exact known rejection proven by this root's receipt, no settings changed by the library.\n";
} catch (Throwable $caught) {
    $failure = $caught;
    throw $caught;
} finally {
    // The first Throwable is never replaced. DDL runs only when no failure is in flight, or when the CURRENT root's own
    // receipt confirms an idle session with no host action and the owner is not stopped. A prior root's receipt, NoAccess
    // or NotAdmitted never clears it. After any unconfirmed end an unset() proves no session end (the Throwable's trace
    // may still reference the PDO), so the fixture is left to the disposable environment and no SQL is sent on the
    // stopped PDO.
    $idle = $failure === null
        || ($receipt !== null
            && $receipt->connectionObservation === Observation::IdleObserved
            && $receipt->hostAction === HostAction::None
            && $owner !== null
            && !$owner->isStopped());
    unset($owner, $root, $pdo);
    if ($created && $idle) {
        php_persistence_example_drop_fixture(static fn(): int|false => $observer->exec("DROP TABLE $table"), $failure);
    } elseif ($created) {
        fwrite(STDERR, "Fixture $table left for the disposable environment: the session end was not confirmed.\n");
    }
}
