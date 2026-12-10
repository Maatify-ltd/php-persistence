<?php

declare(strict_types=1);

/**
 * Transaction capability: PdoTransactionRunner and PdoSavepointTransactionRunner.
 *
 * Demonstrates both outcomes of run():
 * - a package-owned transaction that commits and returns the callback's result;
 * - a package-owned transaction whose callback throws: the callback's own
 *   exception is rethrown unchanged, and this fixture then verifies that no row
 *   was kept.
 *
 * The rollback after a failed callback is best effort in the raw runner (see
 * Package Reference section 5.1), which swallows a failed state check or
 * rollback, so the callback's exception alone proves nothing about the
 * connection. This example proves the rollback only for its own healthy
 * fixture: the connection is observed idle (no SQL is sent on it) and the row
 * count is read from a separate fixture connection before anything else is
 * done. It is not a general guarantee. If that proof cannot be established, the
 * callback's exception escapes unchanged, and this example never runs further
 * SQL on that connection: the next scenario starts on a fresh connection. No
 * connection reuse is certified.
 *
 * The caller-owned example shows a failed callback with successful local
 * undo, proven before it is accepted, followed by the caller committing its
 * earlier write.
 *
 * Run standalone: php examples/transaction_basic_usage.php
 * Requires a real MySQL/MariaDB connection; see examples/_bootstrap.php.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/_bootstrap.php';

use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSavepointTransactionRunner;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;

$pdo = php_persistence_example_connect();
// Fixture setup and cleanup use their own connection, so the example's connection is never used to clean up.
$fixture = php_persistence_example_connect();
// Fixture-only: a metadata lock held by an example connection must not hang the cleanup indefinitely.
$fixture->exec('SET SESSION lock_wait_timeout = 5');
$table = php_persistence_example_table_name('invoices');
$quotedTable = '`' . $table . '`';

php_persistence_example_assert(
    $fixture->exec("CREATE TABLE {$quotedTable} (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, total_cents INT NOT NULL) ENGINE=InnoDB") !== false,
    'failed to create the invoice fixture table',
);

$exampleFailure = null;
try {
    // Input: no active transaction on $pdo yet, so the runner will own one.
    $runner = new PdoTransactionRunner($pdo);

    echo "Input -> PdoTransactionRunner::run() with no active transaction (owns one)\n";

    // Public Call
    $invoiceId = $runner->run(static function () use ($pdo, $quotedTable): int {
        $statement = php_persistence_example_require_statement(
            $pdo->prepare("INSERT INTO {$quotedTable} (total_cents) VALUES (:total)"),
            'failed to prepare the insert statement',
        );
        php_persistence_example_assert($statement->execute(['total' => 1999]), 'failed to insert the invoice');

        return php_persistence_example_to_int($pdo->lastInsertId());
    });

    // Result: the committed row is visible because run() already committed it.
    $countStatement = php_persistence_example_require_statement(
        $pdo->query("SELECT COUNT(*) FROM {$quotedTable} WHERE id = {$invoiceId}"),
        'failed to run the verification query',
    );
    php_persistence_example_assert(!$pdo->inTransaction(), 'the runner left its owned transaction open');
    $persisted = php_persistence_example_to_int($countStatement->fetchColumn());
    php_persistence_example_assert($persisted === 1, 'the committed invoice row is not visible after run() returned');
    echo "Result   -> committed invoice id={$invoiceId}, visible outside the callback\n";

    // Boundary: the callback's own Throwable is rethrown unchanged. The raw runner's
    // cleanup is best effort, so the callback's exception is accepted as the expected
    // outcome only after this fixture observes the connection idle (no SQL sent on
    // it) and a separate connection reads the committed rows. That proves this run
    // only and is no guarantee for other callers; if it cannot be established, the
    // exception escapes unchanged.
    echo "Input -> a second run() whose callback throws after inserting a row\n";
    $failure = new RuntimeException('simulated failure after an uncommitted insert');
    $rolledBack = false;

    try {
        $runner->run(static function () use ($pdo, $quotedTable, $failure): never {
            $statement = php_persistence_example_require_statement(
                $pdo->prepare("INSERT INTO {$quotedTable} (total_cents) VALUES (:total)"),
                'failed to prepare the insert statement',
            );
            php_persistence_example_assert($statement->execute(['total' => 500]), 'failed to insert the rollback fixture');

            throw $failure;
        });
    } catch (Throwable $exception) {
        if ($exception !== $failure) {
            throw $exception; // An unexpected failure keeps its identity and is never replaced.
        }
        try {
            $idle = ! $pdo->inTransaction();
            $committedRows = php_persistence_example_require_statement(
                $fixture->query("SELECT COUNT(*) FROM {$quotedTable}"),
                'failed to run the independent row-count query',
            )->fetchColumn();
            $rolledBack = $idle && php_persistence_example_to_int($committedRows) === 1;
        } catch (Throwable) {
            $rolledBack = false; // A failed proof is not a proof: the callback's own exception escapes below.
        }
        if (! $rolledBack) {
            throw $exception;
        }
    }

    php_persistence_example_assert($rolledBack, 'the expected callback exception did not propagate');
    echo "Boundary -> the connection was observed idle and a separate connection reads only the first committed row; the second insert was rolled back in this run\n";

    // This connection is not reused: the raw runner's own rollback is best effort, so the next scenario starts on a fresh one.
    unset($runner, $countStatement);
    $pdo = php_persistence_example_connect();

    echo "Input -> the caller writes an invoice before running savepoint-local work\n";
    php_persistence_example_assert($pdo->beginTransaction(), 'failed to begin the caller transaction');
    $insert = php_persistence_example_require_statement(
        $pdo->prepare("INSERT INTO {$quotedTable} (total_cents) VALUES (:total)"),
        'failed to prepare the caller transaction insert',
    );
    php_persistence_example_assert($insert->execute(['total' => 2500]), 'failed to insert the earlier caller invoice');

    $readTotals = static function (PDO $connection) use ($quotedTable): array {
        $rows = php_persistence_example_require_statement(
            $connection->query("SELECT total_cents FROM {$quotedTable} ORDER BY id"),
            'failed to read invoice totals',
        );
        $totals = array_map(php_persistence_example_to_int(...), $rows->fetchAll(PDO::FETCH_COLUMN));
        php_persistence_example_assert($rows->closeCursor(), 'failed to close the invoice totals query');

        return $totals;
    };

    $localFailure = new RuntimeException('simulated failure after a savepoint-local insert');
    $originalFailureCaught = false;
    try {
        (new PdoSavepointTransactionRunner($pdo))->run(static function () use ($insert, $localFailure): never {
            php_persistence_example_assert($insert->execute(['total' => 300]), 'failed to insert the savepoint-local invoice');

            throw $localFailure;
        });
    } catch (RuntimeException $caught) {
        if ($caught !== $localFailure) {
            throw $caught;
        }
        // Accepted as the expected outcome only after the local undo is proven: the caller transaction is still
        // active and only the callback's own write is gone. A failed proof leaves the original failure escaping.
        try {
            $undone = $pdo->inTransaction() && $readTotals($pdo) === [1999, 2500];
        } catch (Throwable) {
            $undone = false;
        }
        if (! $undone) {
            throw $caught;
        }
        $originalFailureCaught = true;
    }

    php_persistence_example_assert($originalFailureCaught, 'the original savepoint callback exception did not escape');
    php_persistence_example_assert($pdo->inTransaction(), 'the savepoint runner ended the caller transaction');
    php_persistence_example_assert($readTotals($pdo) === [1999, 2500], 'only the failed callback write should be undone');

    $observer = php_persistence_example_connect();
    php_persistence_example_assert(
        $observer->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED') !== false,
        'failed to set the observer isolation level',
    );
    php_persistence_example_assert($readTotals($observer) === [1999], 'the earlier caller invoice is visible before commit');
    php_persistence_example_assert($pdo->commit(), 'the caller could not commit its earlier invoice');
    php_persistence_example_assert($readTotals($observer) === [1999, 2500], 'the caller commit must persist only the expected invoices');
    echo "Boundary -> local rollback undid the callback write and the caller committed its earlier write\n";

    // Boundary: the configuration-validation failure of the constructor itself.
    $rejected = false;

    try {
        new PdoTransactionRunner($pdo, maxDeadlockRetries: 4);
    } catch (InvalidTransactionConfigurationException) {
        $rejected = true;
    }

    php_persistence_example_assert($rejected, 'an out-of-range deadlock retry limit was accepted');
    echo "Boundary -> maxDeadlockRetries: 4 was rejected with InvalidTransactionConfigurationException\n";
} catch (Throwable $caught) {
    $exampleFailure = $caught;

    throw $caught;
} finally {
    // No SQL is sent on the example's connection to clean up: it may hold a transaction whose state is not confirmed.
    // Dropping the local aliases does not confirm that the server ended that session, so the table is dropped on the
    // separate fixture connection, whose wait for a metadata lock is bounded.
    // A cleanup failure never replaces the first failure.
    unset($runner, $insert, $countStatement, $pdo);
    php_persistence_example_drop_fixture(static fn(): int|false => $fixture->exec("DROP TABLE IF EXISTS {$quotedTable}"), $exampleFailure);
}

echo "OK\n";
