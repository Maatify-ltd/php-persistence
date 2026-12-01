<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Tests\Integration\Support\MatchedTimeoutRelayFence;

require_once __DIR__ . '/MatchedTimeoutRelayFence.php';

/**
 * Test-only packet relay for transaction control. It can disconnect before a
 * command reaches the server or withhold the real server's acknowledgement.
 * The ledger stages print every client command. The withhold-reply stage
 * forwards the target, withholds the server's real OK reply, keeps the server session open
 * after the client gives up, and releases it only on a RELEASE line.
 * The fixture uses local, non-TLS pdo_mysql; credentials are never printed.
 */

/** @param resource $socket */
function readPacketBytes($socket, int $length): string
{
    $bytes = '';
    $remaining = $length;
    while ($remaining > 0) {
        $chunk = fread($socket, $remaining);
        if ($chunk === false || $chunk === '') {
            throw new RuntimeException('The test relay lost a connection.');
        }
        $bytes .= $chunk;
        $remaining -= strlen($chunk);
    }

    return $bytes;
}

/** @param resource $socket */
function writePacketBytes($socket, string $bytes): void
{
    while ($bytes !== '') {
        $written = fwrite($socket, $bytes);
        if ($written === false || $written === 0) {
            throw new RuntimeException('The test relay could not forward a packet.');
        }
        $bytes = substr($bytes, $written);
    }
}

/** Attempts a genuine rival write with a bounded InnoDB lock wait. */
function matchedChallengerTimedOut(string $host, string $port, string $sql): bool
{
    $writer = new PDO(
        'mysql:host=' . $host . ';port=' . $port . ';dbname=' . getenv('PHP_PERSISTENCE_IT_DATABASE'),
        (string) getenv('PHP_PERSISTENCE_IT_USER'),
        (string) getenv('PHP_PERSISTENCE_IT_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 4],
    );
    $writer->exec('SET SESSION innodb_lock_wait_timeout = 1');
    try {
        if ($writer->exec($sql) !== 1) {
            throw new RuntimeException('The competing writer did not affect exactly one row.');
        }
    } catch (PDOException $error) {
        if (($error->errorInfo[0] ?? null) !== 'HY000' || ($error->errorInfo[1] ?? null) !== 1205) {
            throw $error;
        }

        return true;
    }

    return false;
}

$host = getenv('PHP_PERSISTENCE_IT_HOST');
$port = getenv('PHP_PERSISTENCE_IT_PORT');
$target = $argv[1] ?? '';
$stage = $argv[2] ?? '';
$fixtureTable = $argv[3] ?? '';
$matchedKey = $argv[4] ?? '';
$matchedAction = $argv[5] ?? '';
$matchedMode = in_array($stage, ['matched-arrival', 'matched-contender', 'matched-timeout'], true);
$b1Phases = ['precheck', 'park', 'shift', 'finalize', 'delete', 'compact', 'verify', 'undo'];
$b1Fault = $stage === 'b1-invalid-statement' || $stage === 'b1-empty-update';
if ($host === false || $port === false || !in_array($target, [
    'START TRANSACTION READ ONLY',
    'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ',
    'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY',
    'START TRANSACTION READ WRITE',
    'COMMIT',
    'ROLLBACK',
    'COMMIT AND NO CHAIN NO RELEASE',
    'ROLLBACK AND NO CHAIN NO RELEASE',
    'SAVEPOINT',
    'ROLLBACK TO SAVEPOINT',
    'RELEASE SAVEPOINT',
    'SAVEPOINT maatify_wub22_proof',
    'ROLLBACK TO SAVEPOINT maatify_wub22_proof',
    'RELEASE SAVEPOINT maatify_wub22_proof',
    'UPDATE',
], true) || !in_array($stage, [
    'after',
    'before',
    'after-ack',
    'ordering-release-error',
    'ordering-1020',
    'observe-ordering-1020',
    'protected-tail-churn',
    'prequalification-no-sql',
    'b1-invalid-statement',
    'b1-empty-update',
    'matched-arrival',
    'matched-contender',
    'matched-timeout',
    'identity-arrival',
    'page-read-barrier',
    'ledger',
    'withhold-reply',
], true)
    || ($b1Fault && !in_array($fixtureTable, $b1Phases, true))
    || ($stage === 'protected-tail-churn' && preg_match('/\Ait_ordering_scoped_[0-9a-f]{12}\z/', $fixtureTable) !== 1)
    || ($matchedMode && (preg_match('/\Ait_[0-9a-f]{12}_matched\z/', $fixtureTable) !== 1
        || !in_array($matchedKey, ['id', 'target_id'], true)))
    || ($stage === 'matched-arrival' && (!in_array($target, ['ROLLBACK AND NO CHAIN NO RELEASE', 'ROLLBACK TO SAVEPOINT'], true)
        || !in_array($matchedAction, ['', 'gap-open', 'gap-blocked'], true)))
    || ($stage === 'matched-contender' && ($target !== 'UPDATE' || !in_array($matchedAction, ['update', 'delete'], true)))
    || ($stage === 'matched-timeout' && $target !== 'ROLLBACK TO SAVEPOINT')
    || ($stage === 'identity-arrival' && (preg_match('/\Ait_[0-9a-f]{12}_rules\z/', $fixtureTable) !== 1
        || !in_array($target, ['ROLLBACK AND NO CHAIN NO RELEASE', 'ROLLBACK TO SAVEPOINT'], true)
        || $matchedKey !== 'identity' || !in_array($matchedAction, ['gap-open', 'gap-blocked'], true)))
    || ($stage === 'page-read-barrier' && ($target !== 'UPDATE' || preg_match('/\Ait_pagination_[0-9a-f]{12}\z/', $fixtureTable) !== 1
        || !in_array($matchedKey, ['insert', 'update', 'delete', 'soft-delete'], true)))
    || ($stage === 'withhold-reply' && !in_array($target, ['SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY', 'START TRANSACTION READ WRITE', 'SAVEPOINT'], true))
) {
    throw new InvalidArgumentException('Missing relay target.');
}
$listener = stream_socket_server('tcp://127.0.0.1:0');
if ($listener === false) {
    throw new RuntimeException('Could not start the test relay.');
}
try {
    $name = stream_socket_get_name($listener, false);
    echo "READY {$name}\n";
    fflush(STDOUT);
    $client = stream_socket_accept($listener, 10);
    if ($client === false) {
        throw new RuntimeException('No PDO connection reached the test relay.');
    }
    try {
        $server = stream_socket_client('tcp://' . $host . ':' . $port, timeout: 10);
        if ($server === false) {
            throw new RuntimeException('The relay could not reach the database.');
        }
        try {
            stream_set_timeout($client, 10);
            stream_set_timeout($server, 10);
            $awaitingTargetResponse = false;
            $savepointSent = false;
            $barrierWritten = false;
            $orderingErrorSent = false;
            $b1Updates = 0;
            $b1Delete = false;
            $tailReads = 0;
            $matchedReadPrepared = false;
            $matchedReadExecuted = false;
            $matchedChallengeDone = false;
            $timeoutFence = null;
            $ledger = $stage === 'ledger' || $stage === 'withhold-reply';
            $withholding = false;
            $withheld = false;
            $targetPayload = "\x03" . $target;
            // mysqlnd pads native commit() and rollBack() with one trailing space.
            $nativeCompletion = $target === 'COMMIT' || $target === 'ROLLBACK';
            for (;;) {
                $readable = [$client, $server];
                if ($timeoutFence !== null || $withheld) {
                    $readable[] = STDIN;
                }
                $write = $except = null;
                $ready = stream_select($readable, $write, $except, 10);
                if ($ready === false || $ready === 0) {
                    throw new RuntimeException('The relay did not receive a ready peer.');
                }
                $peer = reset($readable);
                if ($ledger && $peer === $client && feof($client)) {
                    echo "CLIENT CLOSED\n";
                    fflush(STDOUT);
                    if ($stage === 'withhold-reply') {
                        // The server session stays open until the test has observed it.
                        $release = [STDIN];
                        if (stream_select($release, $write, $except, 30) !== 1 || fgets(STDIN) !== "RELEASE\n") {
                            throw new RuntimeException('The retained server session was not released by the test.');
                        }
                        echo "SERVER SESSION RELEASED\n";
                        fflush(STDOUT);
                    }
                    break;
                }
                if ($peer === STDIN && $withheld) {
                    // Every client packet sent before this line was already relayed and logged.
                    if (fgets(STDIN) !== "RELEASE\n") {
                        throw new RuntimeException('The retained server session was not released by the test.');
                    }
                    echo "SERVER SESSION RELEASED\n";
                    fflush(STDOUT);
                    break;
                }
                if ($peer === STDIN) {
                    if (fgets(STDIN) !== "CHECK\n" || $timeoutFence?->complete() !== true) {
                        throw new RuntimeException('The real timeout must be followed only by the same-session proof of Host loss.');
                    }
                    echo "HOST LOSS CONFIRMED WITHOUT LATER SQL\n";
                    fflush(STDOUT);
                    break;
                }
                try {
                    $header = readPacketBytes($peer, 4);
                } catch (RuntimeException $closed) {
                    if (!$ledger || $peer !== $client) {
                        throw $closed;
                    }
                    // Report the closed client on the next pass.
                    continue;
                }
                $length = ord($header[0]) | (ord($header[1]) << 8) | (ord($header[2]) << 16);
                $sequence = ord($header[3]);
                $payload = readPacketBytes($peer, $length);
                if ($peer === $server && $sequence === 1) {
                    $timeoutFence?->observeResponse($payload);
                }
                if ($peer === $client && $sequence === 0) {
                    $timeoutFence?->acceptCommand($payload);
                }
                if ($ledger && $peer === $client && $sequence === 0) {
                    $command = $payload[0] ?? '';
                    echo 'COMMAND ' . ($command === "\x03" || $command === "\x16"
                        ? preg_replace('/\s+/', ' ', substr($payload, 1))
                        : '#' . bin2hex($command)) . "\n";
                    fflush(STDOUT);
                }
                if ($stage === 'withhold-reply' && $peer === $server && $withholding) {
                    // Only the real server OK for the target is withheld; an error fails the fixture.
                    if ($sequence !== 1 || !str_starts_with($payload, "\x00")) {
                        throw new RuntimeException('The real server did not acknowledge the withheld target command.');
                    }
                    echo "SERVER OK WITHHELD\n";
                    fflush(STDOUT);
                    $withholding = false;
                    $withheld = true;
                    continue;
                }
                if ($stage === 'withhold-reply' && $peer === $client && $sequence === 0 && !$withheld
                    && ($payload === $targetPayload
                        || ($target === 'SAVEPOINT' && preg_match('/\A\x03SAVEPOINT maatify_persistence_sp_[0-9a-f]{32}\z/', $payload) === 1))
                ) {
                    $withholding = true;
                    writePacketBytes($server, $header . $payload);
                    continue;
                }
                if ($stage === 'page-read-barrier' && !$barrierWritten && $peer === $client && $sequence === 0
                    && (str_starts_with($payload, "\x03") || str_starts_with($payload, "\x16"))
                    && str_contains($payload, $matchedKey === 'insert' ? 'AS filtered_count' : 'SELECT id, tenant_id')
                ) {
                    // Commit one concurrent write on another session before the page read sees this statement.
                    $barrierWriter = new PDO(
                        'mysql:host=' . $host . ';port=' . $port . ';dbname=' . getenv('PHP_PERSISTENCE_IT_DATABASE'),
                        (string) getenv('PHP_PERSISTENCE_IT_USER'),
                        (string) getenv('PHP_PERSISTENCE_IT_PASSWORD'),
                        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 4],
                    );
                    $barrierWriter->exec(match ($matchedKey) {
                        'insert' => "INSERT INTO `$fixtureTable` (tenant_id, category, name, score, is_active, nullable_code, created_at) VALUES (1, 'book', 'Concurrent', 40, 1, NULL, '2026-01-04 00:00:00.000000')",
                        'update' => "UPDATE `$fixtureTable` SET is_active = 0 WHERE tenant_id = 1 AND name = 'Beta'",
                        'soft-delete' => "UPDATE `$fixtureTable` SET deleted_at = '2026-02-01 00:00:00.000000' WHERE tenant_id = 1 AND name = 'Beta'",
                        default => "DELETE FROM `$fixtureTable` WHERE tenant_id = 1 AND name = 'Beta'",
                    });
                    $barrierWriter = null;
                    $barrierWritten = true;
                    echo "BARRIER WRITE COMMITTED\n";
                    fflush(STDOUT);
                }
                if ($stage === 'identity-arrival' && $peer === $client && $sequence === 0) {
                    // The identity locking read is a COM_QUERY with emulated prepares, or a prepare and an execute with native ones.
                    $locking = preg_match('/\A[\x03\x16]SELECT .+ FROM `[^`]+`\.`' . preg_quote($fixtureTable, '/') . '` WHERE .+ FOR UPDATE\z/s', $payload) === 1;
                    if ($locking && $payload[0] === "\x03") {
                        $matchedReadExecuted = true;
                    } elseif ($locking) {
                        $matchedReadPrepared = true;
                    } elseif (str_starts_with($payload, "\x17") && $matchedReadPrepared) {
                        $matchedReadExecuted = true;
                    }
                }
                if ($matchedMode && $peer === $client && $sequence === 0) {
                    if (str_starts_with($payload, "\x16SELECT ") && str_contains($payload, '.`' . $fixtureTable . '`')
                        && str_ends_with($payload, 'WHERE `' . $matchedKey . '` = ? FOR UPDATE')) {
                        $matchedReadPrepared = true;
                    } elseif (str_starts_with($payload, "\x17") && $matchedReadPrepared) {
                        $matchedReadExecuted = true;
                    } elseif (str_starts_with($payload, "\x16UPDATE ") && str_contains($payload, '.`' . $fixtureTable . '`')) {
                        if ($stage !== 'matched-contender' || !$matchedReadExecuted || $matchedChallengeDone) {
                            throw new RuntimeException('Unexpected UPDATE for the matched-mutation fixture.');
                        }
                        // The synchronous native connection closed its successful locking read.
                        // Do not forward the UPDATE prepare until a rival received a real 1205.
                        $rivalSql = $matchedAction === 'delete'
                            ? "DELETE FROM `$fixtureTable` WHERE id = 7"
                            : "UPDATE `$fixtureTable` SET v = 42 WHERE id = 7";
                        if (!matchedChallengerTimedOut($host, $port, $rivalSql)) {
                            throw new RuntimeException('A rival wrote the target before the attempt dispatched its UPDATE.');
                        }
                        $matchedChallengeDone = true;
                        echo "WRITER TIMED OUT BEFORE UPDATE\n";
                        fflush(STDOUT);
                    }
                }
                if ($stage === 'matched-timeout' && $timeoutFence === null && $peer === $server && $matchedReadExecuted
                    && str_starts_with($payload, "\xff") && unpack('v', substr($payload, 1, 2)) === [1 => 1205]) {
                    $timeoutFence = new MatchedTimeoutRelayFence();
                }
                if ($stage === 'prequalification-no-sql' && $peer === $client && $sequence === 0) {
                    if ($payload !== "\x01") {
                        throw new RuntimeException('The unqualified checkout sent a driver command.');
                    }
                    echo "NO SQL BEFORE HANDOFF\n";
                    fflush(STDOUT);
                    break;
                }
                if (($stage === 'ordering-1020' || $stage === 'observe-ordering-1020') && $peer === $client && $sequence === 0) {
                    if (preg_match('/\A\x03SAVEPOINT maatify_persistence_sp_[0-9a-f]{32}\z/', $payload) === 1) {
                        $savepointSent = true;
                    } elseif ($stage === 'ordering-1020' && $savepointSent && preg_match('/\A\x03UPDATE .*?WHERE `id` = /s', $payload) === 1) {
                        $payload = "\x03SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 1020, MESSAGE_TEXT = 'fixture movement failure'";
                        $header = substr(pack('V', strlen($payload)), 0, 3) . $header[3];
                        $orderingErrorSent = true;
                    }
                }
                if ($peer === $server && ($orderingErrorSent || ($savepointSent && $stage === 'observe-ordering-1020'))) {
                    $isOrderingError = str_starts_with($payload, "\xff") && unpack('v', substr($payload, 1, 2)) === [1 => 1020];
                    if ($orderingErrorSent && !$isOrderingError) {
                        throw new RuntimeException('The server did not respond with the expected injected error.');
                    }
                    if ($isOrderingError) {
                        writePacketBytes($client, $header . $payload);
                        $afterError = [$client];
                        if (stream_select($afterError, $write, $except, 0, 500_000) !== 0) {
                            throw new RuntimeException('A packet followed the fenced driver error.');
                        }
                        echo "NO SQL AFTER DRIVER ERROR\n";
                        fflush(STDOUT);
                        break;
                    }
                }
                if ($b1Fault && $peer === $client && $sequence === 0 && str_starts_with($payload, "\x03")) {
                    $sql = substr($payload, 1);
                    $phase = null;
                    if (str_starts_with($sql, 'SHOW CREATE TABLE ')) {
                        $phase = 'precheck';
                    } elseif (str_starts_with($sql, 'SAVEPOINT maatify_persistence_sp_')) {
                        $savepointSent = true;
                    } elseif ($savepointSent && str_starts_with($sql, 'DELETE FROM ')) {
                        $phase = 'delete';
                        $b1Delete = true;
                    } elseif ($savepointSent && str_starts_with($sql, 'UPDATE ')) {
                        $phase = $b1Delete ? 'compact' : (['park', 'shift', 'finalize'][$b1Updates++] ?? null);
                    } elseif ($savepointSent && str_contains($sql, ' AS row_position FROM ')) {
                        $phase = 'verify';
                    } elseif (str_starts_with($sql, 'ROLLBACK TO SAVEPOINT ')) {
                        $phase = 'undo';
                    }
                    if ($phase === 'shift' && $fixtureTable === 'undo' || $phase === $fixtureTable) {
                        $empty = $stage === 'b1-empty-update' || ($phase === 'shift' && $fixtureTable === 'undo');
                        $payload = $empty
                            ? "\x03" . preg_replace('/ WHERE .*?(?= ORDER BY|$)/', ' WHERE 1=0', $sql, 1)
                            : "\x03SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 30001, MESSAGE_TEXT = 'B1 fixture failure'";
                        $header = substr(pack('V', strlen($payload)), 0, 3) . $header[3];
                        echo "B1 PHASE {$phase}\n";
                        fflush(STDOUT);
                    }
                }
                if ($stage === 'protected-tail-churn' && $peer === $client && $sequence === 0
                    && str_starts_with($payload, "\x03SELECT `display_order`")
                    && str_contains($payload, 'FROM `' . $fixtureTable . '`')
                    && str_contains($payload, 'ORDER BY `display_order` DESC, `id` DESC')
                    && str_ends_with($payload, 'FOR UPDATE')
                    && ++$tailReads === 2
                ) {
                    $writer = new PDO(
                        'mysql:host=' . $host . ';port=' . $port . ';dbname=' . getenv('PHP_PERSISTENCE_IT_DATABASE'),
                        (string) getenv('PHP_PERSISTENCE_IT_USER'),
                        (string) getenv('PHP_PERSISTENCE_IT_PASSWORD'),
                        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 4],
                    );
                    $writer->exec('SET SESSION innodb_lock_wait_timeout = 4');
                    $writer->exec("INSERT INTO `$fixtureTable` (scope_key, display_order, label) VALUES ('target', 3, 'new-tail')");
                    echo "TAIL ADVANCED\n";
                    fflush(STDOUT);
                }
                if ($stage === 'ordering-release-error' && $peer === $client && $sequence === 0) {
                    if (preg_match('/\A\x03UPDATE .*?WHERE `id` = /s', $payload) === 1) {
                        $payload .= ' AND 1 = 0';
                        echo "TARGET UPDATE MADE EMPTY\n";
                        fflush(STDOUT);
                    } elseif (preg_match('/\A\x03RELEASE SAVEPOINT maatify_persistence_sp_[0-9a-f]{32}\z/', $payload) === 1) {
                        $payload = "\x03RELEASE SAVEPOINT fixture_savepoint_that_does_not_exist";
                        echo "RELEASE REPLACED AFTER UNDO\n";
                        fflush(STDOUT);
                    }
                    $header = substr(pack('V', strlen($payload)), 0, 3) . $header[3];
                }
                if (!$b1Fault && $peer === $client && $sequence === 0
                    && ($payload === $targetPayload || ($nativeCompletion && $payload === $targetPayload . ' ')
                        || (in_array($target, ['SAVEPOINT', 'ROLLBACK TO SAVEPOINT', 'RELEASE SAVEPOINT'], true)
                            && preg_match('/\A' . preg_quote($targetPayload, '/') . ' maatify_persistence_sp_[0-9a-f]{32}\z/', $payload) === 1))
                ) {
                    if ($stage === 'matched-arrival') {
                        if (!$matchedReadExecuted || $matchedChallengeDone) {
                            throw new RuntimeException('The fixture expected one native locking read before settlement.');
                        }
                        // Try the insertion on another session before forwarding the absence settlement.
                        $row = $matchedAction === ''
                            ? ($matchedKey === 'id' ? '7, 8, 20' : '8, 7, 20')
                            : ($matchedKey === 'id' ? '7, 9, 22' : '8, 7, 22');
                        $blocked = matchedChallengerTimedOut(
                            $host,
                            $port,
                            "INSERT INTO `$fixtureTable` (id, target_id, v) VALUES ($row)",
                        );
                        if ($blocked !== ($matchedAction === 'gap-blocked')) {
                            throw new RuntimeException('The real insert did not respect the fixture isolation level.');
                        }
                        $matchedChallengeDone = true;
                        echo $blocked ? "INSERT TIMED OUT AFTER LOCKING READ\n" : "ARRIVAL AFTER LOCKING READ\n";
                        fflush(STDOUT);
                    } elseif ($stage === 'identity-arrival') {
                        if (!$matchedReadExecuted || $matchedChallengeDone) {
                            throw new RuntimeException('The fixture expected one identity locking read before settlement.');
                        }
                        // Insert the absent identity on another session after the empty locked read and before settlement.
                        $blocked = matchedChallengerTimedOut(
                            $host,
                            $port,
                            "INSERT INTO `$fixtureTable` (st, sid, dk, dv, effect, lifecycle) VALUES ('user', '42', 'country', 'EG', 'allow', 'active')",
                        );
                        if ($blocked !== ($matchedAction === 'gap-blocked')) {
                            throw new RuntimeException('The real insert did not respect the fixture isolation level.');
                        }
                        $matchedChallengeDone = true;
                        echo $blocked ? "INSERT TIMED OUT AFTER LOCKING READ\n" : "ARRIVAL AFTER LOCKING READ\n";
                        fflush(STDOUT);
                    } elseif ($stage === 'before') {
                        echo "COMMAND NOT FORWARDED\n";
                        fflush(STDOUT);
                        break;
                    } else {
                        $awaitingTargetResponse = true;
                    }
                }
                if ($peer === $server && $awaitingTargetResponse) {
                    if ($sequence !== 1 || !str_starts_with($payload, "\x00")) {
                        throw new RuntimeException('The real server did not acknowledge the target command.');
                    }
                    if ($stage === 'after-ack') {
                        writePacketBytes($client, $header . $payload);
                    }
                    echo $stage === 'after-ack' ? "SERVER OK FORWARDED\n" : "SERVER OK WITHHELD\n";
                    fflush(STDOUT);
                    break;
                }
                writePacketBytes($peer === $client ? $server : $client, $header . $payload);
            }
        } finally {
            fclose($server);
        }
    } finally {
        fclose($client);
    }
} finally {
    fclose($listener);
}
