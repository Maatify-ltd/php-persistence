<?php

declare(strict_types=1);

/**
 * Protected UNIQUE-safe ordering (B1) on the Host's own protected checkout.
 *
 * Basic: a global list. Professional: a scoped list (playlists and their items) with an authorization read on the
 * locked parent, an exact affected-row DELETE, a second scope that belongs to another owner and stays untouched, and the
 * Host's own disposal of the checkout. The library never retires a connection for you: the Host reads the receipt and either takes the PDO back
 * or discards it, and a failure in that disposal never replaces the first failure.
 *
 * Run standalone: php examples/ordering_unique_usage.php
 * Requires a real MySQL/MariaDB connection; see examples/_bootstrap.php.
 */

use Maatify\PhpPersistence\Ordering\Config\ScopedOrderingConfig;
use Maatify\PhpPersistence\Ordering\Config\UniqueOrderingConfig;
use Maatify\PhpPersistence\Ordering\Repository\ProtectedScopedOrderingManager;
use Maatify\PhpPersistence\Transaction\Criteria\ProtectedTransactionCommandCatalog;
use Maatify\PhpPersistence\Transaction\Criteria\ProtectedTransactionCommandPlan;
use Maatify\PhpPersistence\Transaction\DTO\ProtectedTransactionSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\ProtectedTransactionDispositionEnum;
use Maatify\PhpPersistence\Transaction\Enum\ProtectedTransactionReasonEnum;
use Maatify\PhpPersistence\Transaction\Repository\PdoProtectedTransactionCheckout;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/_bootstrap.php';

/** Reads the fingerprint of this disposable fixture at deployment time. */
function b1_example_fingerprint(PDO $pdo, string $table): string
{
    $result = php_persistence_example_require_statement($pdo->query('SHOW CREATE TABLE ' . $table), 'Missing table definition');
    $definition = $result->fetchColumn(1);
    $result->closeCursor();
    if (!is_string($definition)) {
        throw new RuntimeException('Missing DDL in SHOW CREATE TABLE.');
    }
    $structural = preg_replace('/^(\) ENGINE=InnoDB) AUTO_INCREMENT=[0-9]+(?= |$)/m', '$1', $definition);
    if ($structural === null) {
        throw new RuntimeException('Unable to fingerprint the table.');
    }

    return hash('sha256', $structural);
}

/** @return array<int, int> id => pos, ordered by position. */
function b1_example_positions(PDO $pdo, string $itemsSql, ?int $scopeId): array
{
    $sql = "SELECT id, pos FROM $itemsSql" . ($scopeId === null ? '' : ' WHERE scope_id = ' . $scopeId) . ' ORDER BY pos';
    $result = php_persistence_example_require_statement($pdo->query($sql), 'Missing ordered rows');
    $positions = [];
    while (($row = $result->fetch(PDO::FETCH_NUM)) !== false) {
        $positions[php_persistence_example_to_int($row[0])] = php_persistence_example_to_int($row[1]);
    }
    $result->closeCursor();

    return $positions;
}

$setup = php_persistence_example_connect();
$schema = php_persistence_example_env('PHP_PERSISTENCE_IT_DATABASE');
$manager = new ProtectedScopedOrderingManager();
$version = php_persistence_example_require_statement($setup->query('SELECT VERSION()'), 'Missing server version')->fetchColumn();
$failure = null;
$tables = [];

try {
    // ---- Basic: a global list --------------------------------------------------------------------------------------
    $items = $schema . '.' . php_persistence_example_table_name('b1_items');
    $anchor = $schema . '.' . php_persistence_example_table_name('b1_anchor');
    $ordering = new ScopedOrderingConfig(table: $items, orderColumn: 'pos', deletedAtColumn: null);
    $itemsSql = $ordering->quotedTable();
    $anchorSql = (new ScopedOrderingConfig(table: $anchor, deletedAtColumn: null))->quotedTable();
    $tables = [$itemsSql, $anchorSql];
    $setup->exec("CREATE TABLE $anchorSql (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB");
    $setup->exec("INSERT INTO $anchorSql (id) VALUES (1)");
    $setup->exec("CREATE TABLE $itemsSql (id INT NOT NULL PRIMARY KEY, pos INT NOT NULL, UNIQUE (pos)) ENGINE=InnoDB");
    // A real Host issues the reviewed receipt outside the request path and obtains the current revision from its deployment settings.
    $config = new UniqueOrderingConfig(
        ordering: $ordering,
        anchorTable: $anchor,
        anchorIdColumn: 'id',
        globalAnchorId: 1,
        maxPosition: 11,
        maxScopeRows: 10,
        schemaAttestation: [
            'formatVersion' => 1,
            'schemaRevision' => 'ordering-demo',
            'serverVersion' => $version,
            'itemsTable' => $items,
            'anchorTable' => $anchor,
            'itemsFingerprint' => b1_example_fingerprint($setup, $itemsSql),
            'anchorFingerprint' => b1_example_fingerprint($setup, $anchorSql),
            'dependenciesReviewed' => true,
            'writersReviewed' => true,
            'anchorProvisioned' => true,
        ],
        activeSchemaRevision: 'ordering-demo',
    );
    $catalog = new ProtectedTransactionCommandCatalog([
        'insert' => new ProtectedTransactionCommandPlan("INSERT INTO $itemsSql (id, pos) VALUES (:id, :position)", ['id', 'position']),
        'delete' => new ProtectedTransactionCommandPlan(
            "DELETE FROM $itemsSql WHERE " . $ordering->quotedIdColumn() . ' = :id AND ' . $ordering->quotedOrderColumn() . ' = :position',
            ['id', 'position'],
        ),
    ]);
    echo "Input -> a global UNIQUE list; append items 1 to 3, move item 3 to the front and delete item 1\n";
    php_persistence_example_in_checkout(
        PdoProtectedTransactionCheckout::attachExclusive(php_persistence_example_connect(), $catalog),
        static function (PdoProtectedTransactionCheckout $checkout) use ($manager, $config): bool {
            foreach ([1, 2, 3] as $id) {
                $position = $manager->getNextUniquePositionForAppend($checkout, $config, scopeId: null);
                php_persistence_example_assert($position === $id, 'Unexpected dense append position.');
                php_persistence_example_assert($checkout->runRegisteredCommand('insert', ['id' => $id, 'position' => $position]) === 1, 'Expected a single row insert.');
            }
            php_persistence_example_assert($manager->moveUniqueWithinScope($checkout, $config, null, 3, 1), 'Expected row 3.');
            php_persistence_example_assert($manager->deleteUniqueWithinScope($checkout, $config, null, 1, 'delete'), 'Expected row 1.');

            return true;
        },
    );
    php_persistence_example_assert(b1_example_positions($setup, $itemsSql, null) === [3 => 1, 2 => 2], 'Unexpected order after compaction.');
    echo "Result -> the global list is [3 => 1, 2 => 2]: appended, moved and compacted, durable after the Host commit\n";

    // ---- Professional: a scoped list with authorization and a second scope ----------------------------------------
    $playlists = $schema . '.' . php_persistence_example_table_name('b1_playlists');
    $playlistItems = $schema . '.' . php_persistence_example_table_name('b1_playlist_items');
    $scopedOrdering = new ScopedOrderingConfig(table: $playlistItems, scopeColumn: 'scope_id', orderColumn: 'pos', deletedAtColumn: null);
    $playlistsSql = (new ScopedOrderingConfig(table: $playlists, deletedAtColumn: null))->quotedTable();
    $playlistItemsSql = $scopedOrdering->quotedTable();
    $tables = [$playlistItemsSql, $playlistsSql, ...$tables];
    // The parent is the anchor: one single-column key and no other unique key. The Host provisions each parent with its scope.
    $setup->exec("CREATE TABLE $playlistsSql (id INT UNSIGNED NOT NULL PRIMARY KEY, owner_id INT UNSIGNED NOT NULL) ENGINE=InnoDB");
    $setup->exec("INSERT INTO $playlistsSql (id, owner_id) VALUES (1, 5), (2, 6)");
    $playlistItemsDdl = "CREATE TABLE $playlistItemsSql (id INT NOT NULL PRIMARY KEY, scope_id INT UNSIGNED NOT NULL, pos INT NOT NULL, "
        . 'UNIQUE (scope_id, pos), CONSTRAINT b1_playlist_scope FOREIGN KEY (scope_id) '
        . "REFERENCES $playlistsSql (id) ON DELETE RESTRICT ON UPDATE RESTRICT) ENGINE=InnoDB";
    $setup->exec($playlistItemsDdl);
    $scopedConfig = new UniqueOrderingConfig(
        ordering: $scopedOrdering,
        anchorTable: $playlists,
        anchorIdColumn: 'id',
        globalAnchorId: null,
        maxPosition: 11,
        maxScopeRows: 10,
        schemaAttestation: [
            'formatVersion' => 1,
            'schemaRevision' => 'ordering-demo-scoped',
            'serverVersion' => $version,
            'itemsTable' => $playlistItems,
            'anchorTable' => $playlists,
            'itemsFingerprint' => b1_example_fingerprint($setup, $playlistItemsSql),
            'anchorFingerprint' => b1_example_fingerprint($setup, $playlistsSql),
            'dependenciesReviewed' => true,
            'writersReviewed' => true,
            'anchorProvisioned' => true,
        ],
        activeSchemaRevision: 'ordering-demo-scoped',
    );
    $scopedCatalog = new ProtectedTransactionCommandCatalog([
        'playlist.authorize' => new ProtectedTransactionCommandPlan("SELECT owner_id FROM $playlistsSql WHERE id = :scope_id FOR UPDATE", ['scope_id'], maxRows: 1),
        'playlist.insert' => new ProtectedTransactionCommandPlan("INSERT INTO $playlistItemsSql (id, scope_id, pos) VALUES (:id, :scope_id, :position)", ['id', 'scope_id', 'position']),
        'playlist.delete' => new ProtectedTransactionCommandPlan(
            "DELETE FROM $playlistItemsSql WHERE `id` = :id AND `scope_id` = :scope_id AND `pos` = :position",
            ['id', 'scope_id', 'position'],
        ),
    ]);
    // Fixture setup, not actor work: the Host provisioned playlist 2 for its owner (6) with one item at position 1.
    $setup->exec("INSERT INTO $playlistItemsSql (id, scope_id, pos) VALUES (21, 2, 1)");
    $actorId = 5;
    $committed = null;
    $refused = null;
    // The authorization locks the parent that is also the ordering anchor; the Host decides on what it reads.
    $authorize = static function (PdoProtectedTransactionCheckout $checkout, int $playlistId) use ($actorId): void {
        $rows = $checkout->runRegisteredCommand('playlist.authorize', ['scope_id' => $playlistId]);
        if (!is_array($rows) || count($rows) !== 1 || php_persistence_example_to_string($rows[0]['owner_id']) !== (string) $actorId) {
            throw new RuntimeException('Playlist unavailable to this actor.');
        }
    };
    echo "Input -> actor 5 owns playlist 1: items 11 to 13 are appended, item 13 moves first and item 11 is removed\n";
    php_persistence_example_in_checkout(
        PdoProtectedTransactionCheckout::attachExclusive(php_persistence_example_connect(), $scopedCatalog),
        static function (PdoProtectedTransactionCheckout $checkout) use ($manager, $scopedConfig, $authorize): bool {
            $authorize($checkout, 1);
            foreach ([11, 12, 13] as $itemId) {
                $position = $manager->getNextUniquePositionForAppend($checkout, $scopedConfig, scopeId: 1);
                php_persistence_example_assert($checkout->runRegisteredCommand('playlist.insert', ['id' => $itemId, 'scope_id' => 1, 'position' => $position]) === 1, 'Expected a single row insert.');
            }
            php_persistence_example_assert($manager->moveUniqueWithinScope($checkout, $scopedConfig, 1, 13, newOrder: 1), 'Expected item 13 in playlist 1.');
            php_persistence_example_assert($manager->deleteUniqueWithinScope($checkout, $scopedConfig, 1, 11, 'playlist.delete'), 'Expected item 11 in playlist 1.');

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
    php_persistence_example_assert(b1_example_positions($setup, $playlistItemsSql, 1) === [13 => 1, 12 => 2], 'Unexpected order of playlist 1.');
    php_persistence_example_assert(b1_example_positions($setup, $playlistItemsSql, 2) === [21 => 1], 'Playlist 2 belongs to another owner and must be unchanged.');
    echo "Result -> playlist 1 is [13 => 1, 12 => 2], durable after the Host commit; playlist 2 is still [21 => 1]\n";

    // Boundary: the same actor is refused on playlist 2 before any mutation. The refusal is the exact exception the Host
    // raised, the Host rolled back its own transaction, and the receipt confirms it before the connection is reused.
    echo "Boundary -> actor 5 tries to append to playlist 2, which belongs to owner 6\n";
    $refusal = null;
    try {
        php_persistence_example_in_checkout(
            PdoProtectedTransactionCheckout::attachExclusive(php_persistence_example_connect(), $scopedCatalog),
            static function (PdoProtectedTransactionCheckout $checkout) use ($manager, $scopedConfig, $authorize): bool {
                $authorize($checkout, 2);
                $manager->getNextUniquePositionForAppend($checkout, $scopedConfig, scopeId: 2);

                return true;
            },
            static function (?ProtectedTransactionSettlementDTO $settled) use (&$refused): void {
                $refused = $settled;
            },
        );
    } catch (RuntimeException $refusalCaught) {
        $refusal = $refusalCaught;
    }
    php_persistence_example_assert(
        $refusal instanceof RuntimeException && $refusal->getMessage() === 'Playlist unavailable to this actor.' && $refusal->getPrevious() === null,
        'The first failure must be the Host authorization refusal, unchanged.',
    );
    php_persistence_example_assert(
        $refused?->reason === ProtectedTransactionReasonEnum::RolledBack && $refused->disposition === ProtectedTransactionDispositionEnum::Reusable,
        'The Host rollback must be confirmed by the receipt.',
    );
    php_persistence_example_assert(
        b1_example_positions($setup, $playlistItemsSql, 1) === [13 => 1, 12 => 2] && b1_example_positions($setup, $playlistItemsSql, 2) === [21 => 1],
        'A refused actor must change nothing in either playlist.',
    );
    echo "Boundary -> the refusal was thrown unchanged, the receipt shows the Host rollback, and both playlists are untouched\n";
} catch (Throwable $caught) {
    $failure = $caught;

    throw $caught;
} finally {
    // Release the fixtures in dependency order. A cleanup failure never replaces the first failure.
    foreach ($tables as $table) {
        php_persistence_example_drop_fixture(static fn(): int|false => $setup->exec("DROP TABLE IF EXISTS $table"), $failure);
    }
}

echo "OK\n";
