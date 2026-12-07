<?php

declare(strict_types=1);

/**
 * Bound matched identity mutations under one root transaction. Unreleased: available from this candidate only, not
 * from tagged 1.1.0. The Host owns this disposable example connection, its SQL mode, its serialized use and its
 * disposal; the library never changes a setting.
 *
 * Simple use: a fresh root per unit of work from the one owner of the connection, and ordinary attempts inside it.
 * Meaning of the results: inside the root an attempt that returns true is PENDING in the root transaction, not
 * committed. Only the root's confirmed COMMIT makes it durable, and `$root->transactionOutcome()` says when that
 * happened. A false or null payload is not a rollback command; throw to roll back.
 *
 * Professional use: read `$root->settlement()` after every return or throw, and never run cleanup or DDL on a
 * connection whose receipt does not confirm an idle session; `failureOf()` names the exact first Throwable of this
 * root and is evidence, never authority.
 */
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptConnectionObservationEnum as Observation;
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

    // Simple use: both children commit together, or neither does.
    $pendingInside = null;
    $root = $owner->newTransaction();
    $changed = $root->run(static function (Owner $context) use ($pdo, $plan, $observer, $scalar, $table, &$pendingInside): bool {
        $first = $context->newAttempt()->runByIdentity($pdo, $plan, 1, ['v' => 8]);
        $second = $context->newAttempt()->runByIdentity($pdo, $plan, 2, ['v' => 9]);
        // True means pending in the root transaction: another connection still sees the old value.
        $pendingInside = $scalar($observer, "SELECT v FROM $table WHERE id=1");

        return $first && $second;
    });
    $receipt = $root->settlement();
    php_persistence_example_assert($changed === true && $pendingInside === '7', 'A child result is pending, not committed, until the root commits');
    php_persistence_example_assert($receipt?->transactionOutcome === Outcome::Committed && $receipt->connectionObservation === Observation::IdleObserved, 'The root receipt confirms the commit and an idle session');
    php_persistence_example_assert($scalar($observer, "SELECT v FROM $table WHERE id=2") === '9', 'The observer sees both durable writes');

    // Professional use: a failure inside the unit of work rolls every child back, and the exact first Throwable is kept.
    $receipt = null;
    $root = $owner->newTransaction();
    $first = null;
    try {
        $root->run(static function (Owner $context) use ($pdo, $plan): void {
            $context->newAttempt()->runByIdentity($pdo, $plan, 1, ['v' => 1]);

            throw new DomainException('the unit of work is rejected');
        });
    } catch (Throwable $caught) {
        $first = $caught;
    }
    $receipt = $root->settlement();
    php_persistence_example_assert($first instanceof DomainException && $receipt === $root->failureOf($first), 'The exact first Throwable maps to this root receipt');
    php_persistence_example_assert($receipt?->transactionOutcome === Outcome::RolledBack && $receipt->connectionObservation === Observation::IdleObserved, 'The rollback is confirmed on an idle session');
    php_persistence_example_assert($scalar($observer, "SELECT v FROM $table WHERE id=1") === '8', 'The rolled back unit changed nothing');
    php_persistence_example_assert(!$owner->isStopped(), 'A confirmed idle handback leaves the owner usable');
    echo "Bound root: children pending until one confirmed commit, rollback on failure with the exact first Throwable, no settings changed by the library.\n";
} catch (Throwable $caught) {
    $failure = $caught;
    throw $caught;
} finally {
    // DDL runs only when no failure is in flight or the last receipt confirmed an idle session. After any unconfirmed
    // end the fixture is left to the disposable environment and no SQL is sent on the stopped PDO.
    $idle = $failure === null || ($receipt !== null && $receipt->connectionObservation === Observation::IdleObserved && $receipt->hostAction->value === 'NONE');
    unset($owner, $root, $pdo);
    if ($created && $idle) {
        php_persistence_example_drop_fixture(static fn(): int|false => $observer->exec("DROP TABLE $table"), $failure);
    } elseif ($created) {
        fwrite(STDERR, "Fixture $table left for the disposable environment: the session end was not confirmed.\n");
    }
}
