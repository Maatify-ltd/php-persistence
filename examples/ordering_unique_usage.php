<?php

declare(strict_types=1);

/**
 * Protected UNIQUE-safe ordering (B1) on the Host's own protected checkout.
 *
 * Basic: a global list. Professional: a scoped list (playlists and their items) with an authorization read on the
 * locked parent, an exact affected-row DELETE, a second scope that stays untouched, and the Host's own disposal of the
 * checkout. The library never retires a connection for you: the Host reads the receipt and either takes the PDO back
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

/**
 * Runs the Host's work in one protected transaction and disposes of the checkout from its own receipt.
 * The first failure is rethrown unchanged. A failed rollback or a failed handoff while it is in flight is reported
 * as a separate secondary failure; without a first failure a failed handoff is the failure. A checkout with no
 * confirmed end, or whose receipt requires discard, is discarded: it is never returned and never given more SQL.
 *
 * @param Closure(PdoProtectedTransactionCheckout): void $work
 */
function b1_example_in_checkout(PdoProtectedTransactionCheckout $checkout, Closure $work): void
{
    $primary = null;
    try {
        $checkout->begin();
        $work($checkout);
        $checkout->commit();
    } catch (Throwable $failure) {
        $primary = $failure;
        if ($checkout->settlement() === null) {
            try {
                $checkout->rollBack();
            } catch (Throwable $rollbackFailure) {
                fwrite(STDERR, 'Secondary failure (rollback): ' . $rollbackFailure->getMessage() . "\n");
            }
        }

        throw $failure;
    } finally {
        try {
            if (php_persistence_example_checkout_action($checkout->settlement()?->disposition, $primary !== null) === 'discard') {
                $checkout->discardForHost();
            } else {
                $checkout->returnForHost();
            }
        } catch (Throwable $disposalFailure) {
            if ($primary === null) {
                throw $disposalFailure;
            }
            fwrite(STDERR, 'Secondary failure (disposal): ' . $disposalFailure->getMessage() . "\n");
        }
    }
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
    b1_example_in_checkout(
        PdoProtectedTransactionCheckout::attachExclusive(php_persistence_example_connect(), $catalog),
        static function (PdoProtectedTransactionCheckout $checkout) use ($manager, $config): void {
            foreach ([1, 2, 3] as $id) {
                $position = $manager->getNextUniquePositionForAppend($checkout, $config, scopeId: null);
                php_persistence_example_assert($position === $id, 'Unexpected dense append position.');
                php_persistence_example_assert($checkout->runRegisteredCommand('insert', ['id' => $id, 'position' => $position]) === 1, 'Expected a single row insert.');
            }
            php_persistence_example_assert($manager->moveUniqueWithinScope($checkout, $config, null, 3, 1), 'Expected row 3.');
            php_persistence_example_assert($manager->deleteUniqueWithinScope($checkout, $config, null, 1, 'delete'), 'Expected row 1.');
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
    $actorId = 5;
    echo "Input -> playlist 1 (owner 5) gets items 11 to 13, item 13 moves first and item 11 is removed; playlist 2 gets item 21\n";
    b1_example_in_checkout(
        PdoProtectedTransactionCheckout::attachExclusive(php_persistence_example_connect(), $scopedCatalog),
        static function (PdoProtectedTransactionCheckout $checkout) use ($manager, $scopedConfig, $actorId): void {
            // The authorization locks the parent that is also the ordering anchor; the Host decides on what it reads.
            $rows = $checkout->runRegisteredCommand('playlist.authorize', ['scope_id' => 1]);
            php_persistence_example_assert(is_array($rows) && count($rows) === 1 && php_persistence_example_to_string($rows[0]['owner_id']) === (string) $actorId, 'Playlist unavailable to this actor.');
            foreach ([11, 12, 13] as $itemId) {
                $position = $manager->getNextUniquePositionForAppend($checkout, $scopedConfig, scopeId: 1);
                php_persistence_example_assert($checkout->runRegisteredCommand('playlist.insert', ['id' => $itemId, 'scope_id' => 1, 'position' => $position]) === 1, 'Expected a single row insert.');
            }
            php_persistence_example_assert($manager->moveUniqueWithinScope($checkout, $scopedConfig, 1, 13, newOrder: 1), 'Expected item 13 in playlist 1.');
            php_persistence_example_assert($manager->deleteUniqueWithinScope($checkout, $scopedConfig, 1, 11, 'playlist.delete'), 'Expected item 11 in playlist 1.');
            // Another scope is its own list with its own anchor lock.
            $position = $manager->getNextUniquePositionForAppend($checkout, $scopedConfig, scopeId: 2);
            php_persistence_example_assert($checkout->runRegisteredCommand('playlist.insert', ['id' => 21, 'scope_id' => 2, 'position' => $position]) === 1, 'Expected a single row insert.');
        },
    );
    php_persistence_example_assert(b1_example_positions($setup, $playlistItemsSql, 1) === [13 => 1, 12 => 2], 'Unexpected order of playlist 1.');
    php_persistence_example_assert(b1_example_positions($setup, $playlistItemsSql, 2) === [21 => 1], 'Playlist 2 must hold only its own item.');
    echo "Result -> playlist 1 is [13 => 1, 12 => 2] after the move and the compaction, playlist 2 is [21 => 1], both durable after the Host commit\n";

    // Boundary: the Host's authorization decides. An actor that does not own the playlist is refused before any write, the checkout ends
    // by the Host's own rollback, and the first failure is the one that is thrown.
    echo "Boundary -> an actor that does not own playlist 1 is refused before any write\n";
    $refused = null;
    try {
        b1_example_in_checkout(
            PdoProtectedTransactionCheckout::attachExclusive(php_persistence_example_connect(), $scopedCatalog),
            static function (PdoProtectedTransactionCheckout $checkout) use ($manager, $scopedConfig): void {
                $rows = $checkout->runRegisteredCommand('playlist.authorize', ['scope_id' => 1]);
                if (!is_array($rows) || count($rows) !== 1 || php_persistence_example_to_string($rows[0]['owner_id']) !== '99') {
                    throw new RuntimeException('Playlist unavailable to this actor.');
                }
                $manager->getNextUniquePositionForAppend($checkout, $scopedConfig, scopeId: 1);
            },
        );
    } catch (RuntimeException $refusal) {
        $refused = $refusal;
    }
    php_persistence_example_assert($refused instanceof RuntimeException && $refused->getMessage() === 'Playlist unavailable to this actor.', 'The first failure must be the authorization refusal.');
    php_persistence_example_assert(b1_example_positions($setup, $playlistItemsSql, 1) === [13 => 1, 12 => 2], 'A refused actor must change nothing.');
    echo "Boundary -> the refusal was thrown unchanged, the Host rolled back its own transaction, and playlist 1 is untouched\n";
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
