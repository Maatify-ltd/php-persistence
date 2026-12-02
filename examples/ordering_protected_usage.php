<?php

declare(strict_types=1);

/**
 * Traditional scoped ordering inside the Host's own protected transaction.
 *
 * The Host locks the parent row of the list with a registered `SELECT ... FOR UPDATE`, takes the next position under
 * that lock, inserts through a registered command and moves a row, all in one transaction that nobody else can see
 * until the Host commits. A second run shows the failure path: the Host rolls back and the change disappears. The
 * Host reads the settlement receipt and takes the PDO back or discards it; the library never retires a connection.
 *
 * Run standalone: php examples/ordering_protected_usage.php
 * Requires a real MySQL/MariaDB connection; see examples/_bootstrap.php.
 */

use Maatify\PhpPersistence\Ordering\Config\ScopedOrderingConfig;
use Maatify\PhpPersistence\Ordering\Repository\ProtectedScopedOrderingManager;
use Maatify\PhpPersistence\Transaction\Criteria\ProtectedTransactionCommandCatalog;
use Maatify\PhpPersistence\Transaction\Criteria\ProtectedTransactionCommandPlan;
use Maatify\PhpPersistence\Transaction\DTO\ProtectedTransactionSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\ProtectedTransactionDispositionEnum;
use Maatify\PhpPersistence\Transaction\Enum\ProtectedTransactionReasonEnum;
use Maatify\PhpPersistence\Transaction\Repository\PdoProtectedTransactionCheckout;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/_bootstrap.php';

/** @return list<int> ids ordered by position inside one scope, as another connection sees them. */
function protected_example_order(PDO $observer, string $table, int $scope): array
{
    $result = php_persistence_example_require_statement(
        $observer->query("SELECT id FROM $table WHERE method_id = $scope ORDER BY display_order"),
        'Missing ordered rows',
    );
    $ids = [];
    while (($row = $result->fetch(PDO::FETCH_NUM)) !== false) {
        $ids[] = php_persistence_example_to_int($row[0]);
    }
    $result->closeCursor();

    return $ids;
}

$observer = php_persistence_example_connect();
$schema = php_persistence_example_env('PHP_PERSISTENCE_IT_DATABASE');
$items = php_persistence_example_table_name('protected_rates');
$parents = php_persistence_example_table_name('protected_methods');
$failure = null;
$tables = [];

try {
    $ordering = new ScopedOrderingConfig(table: $schema . '.' . $items, scopeColumn: 'method_id', deletedAtColumn: null);
    $parentTable = (new ScopedOrderingConfig(table: $schema . '.' . $parents, deletedAtColumn: null))->quotedTable();
    $itemTable = $ordering->quotedTable();
    $tables = [$itemTable, $parentTable];
    $observer->exec("CREATE TABLE $parentTable (id INT NOT NULL PRIMARY KEY, active TINYINT NOT NULL) ENGINE=InnoDB");
    $observer->exec("CREATE TABLE $itemTable (id INT NOT NULL PRIMARY KEY, method_id INT NOT NULL, display_order INT NOT NULL, KEY (method_id, display_order)) ENGINE=InnoDB");
    $observer->exec("INSERT INTO $parentTable (id, active) VALUES (7, 1)");
    $observer->exec("INSERT INTO $itemTable (id, method_id, display_order) VALUES (1, 7, 1), (2, 7, 2)");

    $catalog = new ProtectedTransactionCommandCatalog([
        'method.lock' => new ProtectedTransactionCommandPlan("SELECT active FROM $parentTable WHERE id = :method_id FOR UPDATE", ['method_id'], maxRows: 1),
        'rate.insert' => new ProtectedTransactionCommandPlan("INSERT INTO $itemTable (id, method_id, display_order) VALUES (:id, :method_id, :position)", ['id', 'method_id', 'position']),
    ]);
    $manager = new ProtectedScopedOrderingManager();

    $committed = null;
    $rolledBack = null;
    // The Host's work: prove the parent lock, take the next position under it and insert. A missing parent row or a
    // wrong affected-row count is a failure; the example never goes on without a proved lock.
    $append = static function (PdoProtectedTransactionCheckout $checkout, int $rateId) use ($manager, $ordering): int {
        $locked = $checkout->runRegisteredCommand('method.lock', ['method_id' => 7]);
        php_persistence_example_assert(is_array($locked) && count($locked) === 1, 'The parent row must exist and be locked.');
        $position = $manager->getNextPositionForUpdate($checkout, $ordering, scopeValue: 7);
        php_persistence_example_assert($checkout->runRegisteredCommand('rate.insert', ['id' => $rateId, 'method_id' => 7, 'position' => $position]) === 1, 'Expected a single row insert.');

        return $position;
    };

    // ---- Commit path ---------------------------------------------------------------------------------------------
    echo "Input -> lock method 7, append rate 3 under the lock and move it to the front, then commit\n";
    php_persistence_example_in_checkout(
        PdoProtectedTransactionCheckout::attachExclusive(php_persistence_example_connect(), $catalog),
        static function (PdoProtectedTransactionCheckout $checkout) use ($manager, $ordering, $append, $observer, $itemTable): bool {
            php_persistence_example_assert($append($checkout, 3) === 3, 'Unexpected next position.');
            php_persistence_example_assert($manager->moveWithinScope($checkout, $ordering, 7, 3, newOrder: 1), 'Expected row 3 in scope 7.');
            // Another connection sees nothing of this until the Host commits.
            php_persistence_example_assert(protected_example_order($observer, $itemTable, 7) === [1, 2], 'The change must stay invisible before the commit.');

            return true;
        },
        static function (?ProtectedTransactionSettlementDTO $settled) use (&$committed): void {
            $committed = $settled;
        },
    );
    php_persistence_example_assert(
        $committed?->reason === ProtectedTransactionReasonEnum::Committed && $committed->disposition === ProtectedTransactionDispositionEnum::Reusable,
        'The commit must be confirmed and the connection reusable.',
    );
    php_persistence_example_assert(protected_example_order($observer, $itemTable, 7) === [3, 1, 2], 'Unexpected durable order.');
    echo "Result -> the order is [3, 1, 2] and visible to other connections only after the Host commit\n";

    // ---- Rollback path -------------------------------------------------------------------------------------------
    echo "Input -> the same locked append, then the Host decides to roll back\n";
    php_persistence_example_in_checkout(
        PdoProtectedTransactionCheckout::attachExclusive(php_persistence_example_connect(), $catalog),
        static function (PdoProtectedTransactionCheckout $checkout) use ($append): bool {
            php_persistence_example_assert($append($checkout, 4) === 4, 'Unexpected next position.');

            return false;
        },
        static function (?ProtectedTransactionSettlementDTO $settled) use (&$rolledBack): void {
            $rolledBack = $settled;
        },
    );
    php_persistence_example_assert(
        $rolledBack?->reason === ProtectedTransactionReasonEnum::RolledBack && $rolledBack->disposition === ProtectedTransactionDispositionEnum::Reusable,
        'The rollback must be confirmed and the connection reusable.',
    );
    php_persistence_example_assert(protected_example_order($observer, $itemTable, 7) === [3, 1, 2], 'A rolled back append must leave no row.');
    echo "Result -> the receipt confirmed the rollback and the order is still [3, 1, 2]\n";
} catch (Throwable $caught) {
    $failure = $caught;

    throw $caught;
} finally {
    foreach ($tables as $table) {
        php_persistence_example_drop_fixture(static fn(): int|false => $observer->exec("DROP TABLE IF EXISTS $table"), $failure);
    }
}

echo "OK\n";
