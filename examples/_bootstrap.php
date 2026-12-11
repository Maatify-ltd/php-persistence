<?php

declare(strict_types=1);

/**
 * Shared connection plumbing for the runnable examples in this directory.
 *
 * This file is support code for the examples, not itself a demonstration of the
 * package's Public API and not meant to be executed directly. Each example
 * connects using the same environment-variable contract the repository's own
 * Integration infrastructure already provisions (see
 * docs/architecture/CI_AND_INTEGRATION.md), so the examples can be smoke-executed
 * against a real MySQL/MariaDB service without inventing a second database stack.
 */

/**
 * Reads a required environment variable, or fails with guidance instead of a
 * confusing PDO connection error.
 */
function php_persistence_example_env(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        fwrite(
            STDERR,
            "Missing required environment variable {$name}.\n"
                . "This example needs a real MySQL/MariaDB connection. Run it through\n"
                . "'composer examples:smoke' (starts a disposable service via the\n"
                . "repository's Integration infrastructure), or set PHP_PERSISTENCE_IT_*\n"
                . "yourself to point at a disposable database; see\n"
                . "docs/guides/USAGE_GUIDE.md and CONTRIBUTING.md.\n",
        );
        exit(1);
    }

    return $value;
}

/**
 * Connects using the same PHP_PERSISTENCE_IT_* variables the Integration suite
 * uses (scripts/integration-support.php), so this example runs unchanged whether
 * it is smoke-executed by this repository's own infrastructure or pointed at a
 * developer's own MySQL/MariaDB instance.
 */
function php_persistence_example_connect(): PDO
{
    $host = php_persistence_example_env('PHP_PERSISTENCE_IT_HOST');
    $port = php_persistence_example_env('PHP_PERSISTENCE_IT_PORT');
    $database = php_persistence_example_env('PHP_PERSISTENCE_IT_DATABASE');
    $user = php_persistence_example_env('PHP_PERSISTENCE_IT_USER');
    $password = php_persistence_example_env('PHP_PERSISTENCE_IT_PASSWORD');

    return new PDO(
        "mysql:host={$host};port={$port};dbname={$database}",
        $user,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5],
    );
}

/**
 * A fixture table name that is very unlikely to collide with another run: a fixed prefix, the label and four random
 * bytes. Unlikely is not impossible, and the name guarantees nothing about cleanup. Each example drops its own table
 * explicitly, and 'composer examples:smoke' independently checks for residue after the run.
 *
 * @return non-empty-string
 */
function php_persistence_example_table_name(string $label): string
{
    return 'php_persistence_example_' . $label . '_' . bin2hex(random_bytes(4));
}

/**
 * Casts a PDO-returned scalar to int after confirming its actual type, since
 * pdo_mysql may represent a numeric column as a string depending on its
 * configuration and a blind cast of a `mixed` database value is not safe.
 */
function php_persistence_example_to_int(mixed $value): int
{
    if (is_int($value)) {
        return $value;
    }
    if (is_string($value) || is_float($value)) {
        return (int) $value;
    }
    throw new RuntimeException('Expected a scalar database value, got ' . get_debug_type($value));
}

/**
 * Exact integer observation for the fixture proofs: a native int, or a string that is exactly the canonical decimal
 * representation of an int inside the PHP integer range (no sign other than a leading minus, no leading zeros or
 * whitespace, no fraction or exponent, no "-0"). Floats, other types and any other string are refused instead of being
 * cast into a match. Deliberately separate from php_persistence_example_to_int(), which stays permissive for the other examples.
 *
 * @throws RuntimeException When the observation is not an exact integer.
 */
function php_persistence_example_exact_int(mixed $value): int
{
    if (is_int($value)) {
        return $value;
    }
    if (is_string($value) && preg_match('/\A(?:0|-?[1-9][0-9]*)\z/', $value) === 1) {
        $int = (int) $value;
        if ((string) $int === $value) {
            return $int;
        }
    }

    throw new RuntimeException('The observation was not an exact integer: ' . get_debug_type($value));
}

/**
 * Casts a PDO-returned scalar to string after confirming its actual type; see
 * php_persistence_example_to_int().
 */
function php_persistence_example_to_string(mixed $value): string
{
    if (is_string($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }
    throw new RuntimeException('Expected a scalar database value, got ' . get_debug_type($value));
}

/**
 * Fails the example with a clear message instead of a bare assertion failure.
 */
function php_persistence_example_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Narrows PDO::prepare()/PDO::query()'s `PDOStatement|false` return to
 * `PDOStatement`, failing the example with a clear message instead of a bare
 * type error when preparation fails.
 */
function php_persistence_example_require_statement(PDOStatement|false $statement, string $message): PDOStatement
{
    if ($statement === false) {
        throw new RuntimeException($message);
    }

    return $statement;
}

/**
 * Chooses how the Host disposes of a protected checkout from the checkout's own receipt. Only a confirmed end lets
 * the Host take the PDO back: `Reusable` after a finished transaction, or `Unchanged` for a checkout that was
 * cancelled before it touched anything. No receipt is not a confirmed end, and `DiscardRequired` forbids reuse:
 * both are discarded, never returned and never given more SQL.
 *
 * @return 'return'|'discard'
 */
function php_persistence_example_checkout_action(?Maatify\PhpPersistence\Transaction\Enum\ProtectedTransactionDispositionEnum $disposition): string
{
    return $disposition === Maatify\PhpPersistence\Transaction\Enum\ProtectedTransactionDispositionEnum::Reusable
        || $disposition === Maatify\PhpPersistence\Transaction\Enum\ProtectedTransactionDispositionEnum::Unchanged
        ? 'return'
        : 'discard';
}

/**
 * Disposes of a protected checkout from its receipt. A failure while taking the PDO back or discarding it never
 * replaces the first failure: with one in flight it is reported as a secondary failure, and without one it is the
 * failure. A checkout that finished without any confirmed end is discarded and then reported as a failure of its own.
 *
 * @param Closure(): mixed $takeBack
 * @param Closure(): mixed $discard
 * @param (Closure(string): void)|null $report Receives the secondary failure message; defaults to STDERR.
 */
function php_persistence_example_dispose(
    ?Maatify\PhpPersistence\Transaction\Enum\ProtectedTransactionDispositionEnum $disposition,
    ?Throwable $primary,
    Closure $takeBack,
    Closure $discard,
    ?Closure $report = null,
): void {
    $report ??= static function (string $message): void {
        fwrite(STDERR, $message . "\n");
    };
    try {
        if (php_persistence_example_checkout_action($disposition) === 'return') {
            $takeBack();

            return;
        }
        $discard();
    } catch (Throwable $disposalFailure) {
        if ($primary === null) {
            throw $disposalFailure;
        }
        $report('Secondary failure (disposal): ' . $disposalFailure->getMessage());

        return;
    }
    if ($primary === null && $disposition === null) {
        throw new RuntimeException('The checkout ended without a confirmed outcome and was discarded.');
    }
}

/**
 * Runs the Host's work in one protected transaction and disposes of the checkout from its own receipt. The work
 * returns true to commit and false to roll back. The first failure is rethrown unchanged; a failed rollback is a
 * secondary failure. The caller keeps the checkout and reads its immutable receipt with `settlement()` afterwards.
 *
 * @param Closure(Maatify\PhpPersistence\Transaction\Repository\PdoProtectedTransactionCheckout): bool $work
 */
function php_persistence_example_in_checkout(
    Maatify\PhpPersistence\Transaction\Repository\PdoProtectedTransactionCheckout $checkout,
    Closure $work,
): void {
    $primary = null;
    try {
        $checkout->begin();
        if ($work($checkout)) {
            $checkout->commit();
        } else {
            $checkout->rollBack();
        }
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
        php_persistence_example_dispose(
            $checkout->settlement()?->disposition,
            $primary,
            static function () use ($checkout): void {
                $checkout->returnForHost();
            },
            static function () use ($checkout): void {
                $checkout->discardForHost();
            },
        );
    }
}

/**
 * Runs one fixture cleanup step. A cleanup failure, including a `false` result, never replaces a failure that is
 * already in flight, and without one it fails the example: a green run must have cleaned up.
 *
 * @param Closure(): mixed $cleanup
 */
function php_persistence_example_drop_fixture(Closure $cleanup, ?Throwable $inFlight): void
{
    try {
        if ($cleanup() === false) {
            throw new RuntimeException('The fixture cleanup was not acknowledged.');
        }
    } catch (Throwable $failure) {
        if ($inFlight === null) {
            throw $failure;
        }
        fwrite(STDERR, 'Fixture cleanup failed: ' . $failure->getMessage() . "\n");
    }
}

/**
 * The exact server session of a Host connection, read under the Host's own authority with an acknowledged cursor
 * release and a canonical positive id; anything else fails. Read it once, before any fixture work, so a later
 * session-end proof names exactly this session.
 */
function php_persistence_example_session_id(PDO $pdo): string
{
    $statement = php_persistence_example_require_statement($pdo->query('SELECT CONNECTION_ID()'), 'The session identity read failed');
    $value = $statement->fetchColumn();
    php_persistence_example_assert($statement->closeCursor(), 'The session identity cursor release must be acknowledged');
    $session = is_int($value) ? (string) $value : $value;
    if (!is_string($session) || preg_match('/\A[1-9][0-9]*\z/', $session) !== 1) {
        throw new RuntimeException('Invalid session identity');
    }

    return $session;
}

/**
 * Whether an independent observer reads that exactly this server session is still listed. The id stays the canonical
 * decimal string and is never narrowed to int or float. Only a canonical count (acknowledged cursor release included)
 * answers: `false` is a positively read zero. A non-canonical id, a failed read or cursor release, or a non-canonical
 * count throws, so an unreadable answer is never mistaken for an absent session. It sends no SQL on the Host connection.
 *
 * @throws RuntimeException When the observation cannot be trusted.
 */
function php_persistence_example_session_listed(PDO $observer, string $session): bool
{
    if (preg_match('/\A[1-9][0-9]*\z/', $session) !== 1) {
        throw new RuntimeException('Invalid session identity');
    }
    $statement = $observer->query('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ' . $session);
    if ($statement === false) {
        throw new RuntimeException('The session observation failed');
    }
    $count = $statement->fetchColumn();
    if ($statement->closeCursor() !== true) {
        throw new RuntimeException('The session observation cursor release was not acknowledged');
    }
    $count = is_int($count) ? (string) $count : $count;
    if (!is_string($count) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $count) !== 1) {
        throw new RuntimeException('The session observation was not canonical');
    }

    return $count !== '0';
}

/**
 * Whether an independent observer positively reads that exactly this server session has ended: a canonical zero count,
 * each read with an acknowledged cursor release, retried briefly. It never throws and sends no SQL on the Host
 * connection itself; an unreadable, non-canonical or still live answer is "not proven". Release every reference to the
 * Host PDO first (including a caught Throwable whose trace may hold it).
 */
function php_persistence_example_session_ended(PDO $observer, string $session): bool
{
    if (preg_match('/\A[1-9][0-9]*\z/', $session) !== 1) {
        return false;
    }
    for ($attempt = 0; $attempt < 30; ++$attempt) {
        gc_collect_cycles();
        try {
            if (!php_persistence_example_session_listed($observer, $session)) {
                return true;
            }
        } catch (Throwable) {
            return false;
        }
        usleep(100_000);
    }

    return false;
}

/**
 * Runs an operation that the example expects to fail, and returns the exact Throwable it raised. Three outcomes stay
 * distinct. The operation returning normally is a legitimate fixture assertion failure (the expected failure did not
 * occur). A Throwable is consumed only when `$isExpected` returns exactly `true`: that predicate is best-effort
 * classification from the caller's own local evidence (the fixture phase, the failure's own receipt, the recovery
 * facts), never the failure's class alone. A predicate that returns anything else or that itself throws (for example
 * an unreadable diagnostic accessor) cannot establish the expected failure, so the original Throwable is rethrown as the
 * same object and is never replaced by the classification failure, an assertion or another exception.
 *
 * @param Closure(): mixed $operation
 * @param Closure(Throwable): bool $isExpected
 */
function php_persistence_example_expect_failure(Closure $operation, Closure $isExpected, string $missing): Throwable
{
    try {
        $operation();
    } catch (Throwable $failure) {
        try {
            $established = $isExpected($failure) === true;
        } catch (Throwable) {
            $established = false;
        }
        if ($established) {
            return $failure;
        }

        throw $failure;
    }

    throw new RuntimeException($missing);
}

/**
 * Accepts an already classified expected failure only after the caller's own receipt and recovery facts are proven.
 * `$proof` is best-effort evidence: it returns normally only when it answers exactly `true`. Anything else, including a
 * proof that throws (for example an unreadable observation), cannot establish the expected outcome, so the original
 * Throwable is rethrown as the same object and the proof's own failure never replaces it.
 *
 * @param Closure(): bool $proof
 */
function php_persistence_example_accept_proven_failure(Throwable $failure, Closure $proof): void
{
    try {
        $proven = $proof() === true;
    } catch (Throwable) {
        $proven = false;
    }
    if (! $proven) {
        throw $failure;
    }
}

/**
 * Fixture only: simulates the loss of `$session` from outside by sending KILL CONNECTION on the independent `$admin`
 * connection. It returns normally only after the server acknowledged the KILL, and records that in `$loss`. A setup that
 * is not acknowledged (a `false` result) or that throws is its own fixture failure: it is recorded, a thrown Throwable is
 * rethrown as the same object, and any later call rethrows that recorded failure without sending another KILL, so no
 * post-setup work follows an unacknowledged setup. An acknowledged loss is sent only once. `$session` is the trusted,
 * already acquired canonical Host session identity (see php_persistence_example_session_id()); it is not validated here.
 *
 * @param array{acknowledged: bool, failure: ?Throwable} $loss
 */
function php_persistence_example_simulate_session_loss(PDO $admin, string $session, array &$loss): void
{
    if ($loss['failure'] !== null) {
        throw $loss['failure'];
    }
    if ($loss['acknowledged']) {
        return;
    }
    try {
        $result = $admin->exec('KILL CONNECTION ' . $session);
    } catch (Throwable $setup) {
        $loss['failure'] = $setup;

        throw $setup;
    }
    if ($result === false) {
        $loss['failure'] = new RuntimeException('The simulated session loss was not acknowledged by the server.');

        throw $loss['failure'];
    }
    $loss['acknowledged'] = true;
}

/**
 * The raw transaction runner example's proof that its own rollback happened, for this healthy fixture only: the suspect
 * connection is observed idle with a local check (no SQL is sent on it) and an independent connection reads exactly
 * `$expectedRows` committed rows. The count must be an exact integer observation (php_persistence_example_exact_int())
 * and its cursor release must be acknowledged; an unreadable, fractional, non-canonical or out-of-range count throws, so the
 * caller keeps the original failure.
 */
function php_persistence_example_raw_rollback_proven(PDO $suspect, PDO $independent, string $quotedTable, int $expectedRows): bool
{
    if ($suspect->inTransaction()) {
        return false;
    }
    $statement = php_persistence_example_require_statement(
        $independent->query("SELECT COUNT(*) FROM {$quotedTable}"),
        'failed to run the independent row-count query',
    );
    $count = php_persistence_example_exact_int($statement->fetchColumn());
    if ($statement->closeCursor() !== true) {
        throw new RuntimeException('The independent row-count cursor release was not acknowledged');
    }

    return $count === $expectedRows;
}

/**
 * Reads the invoice totals in id order as exact integers, with an acknowledged cursor release. A failed query, a total that
 * is not an exact integer observation, or a cursor release that is not acknowledged throws.
 *
 * @return list<int>
 */
function php_persistence_example_read_totals(PDO $connection, string $quotedTable): array
{
    $rows = php_persistence_example_require_statement(
        $connection->query("SELECT total_cents FROM {$quotedTable} ORDER BY id"),
        'failed to read invoice totals',
    );
    $totals = array_values(array_map(php_persistence_example_exact_int(...), $rows->fetchAll(PDO::FETCH_COLUMN)));
    if ($rows->closeCursor() !== true) {
        throw new RuntimeException('The invoice totals cursor release was not acknowledged');
    }

    return $totals;
}

/**
 * The caller-owned example's proof of a local undo: the caller's transaction is still active and the totals it reads, as
 * exact integers (see php_persistence_example_read_totals()), equal `$expectedTotals` (the callback's own write is gone).
 * Anything unreadable throws, so the caller keeps the original failure.
 *
 * @param Closure(PDO): list<int> $readTotals
 * @param list<int> $expectedTotals
 */
function php_persistence_example_local_undo_proven(PDO $caller, Closure $readTotals, array $expectedTotals): bool
{
    return $caller->inTransaction() && $readTotals($caller) === $expectedTotals;
}

/**
 * The resource scope example's one expected failure, decided from the actual tracked facts only: the escaping Throwable
 * is exactly the tracked operation's first, `failureOf()` maps it to that operation's same historical receipt, the
 * failure is the verified intended duplicate key (DEC-052 E1), the operation's own rollback and idle end are confirmed,
 * the owner is stopped, the trusted acquisition was affirmative, and the qualified release ran exactly once and
 * completed affirmatively with its cursor closed. Anything else is not the expected path: the caller rethrows the exact
 * escaping Throwable unchanged (a failed release stays a secondary failure and never replaces it).
 */
function php_persistence_example_composite_failure_expected(
    Throwable $escaped,
    ?Throwable $first,
    ?Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO $evidence,
    ?Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO $receipt,
    bool $stopped,
    bool $acquired,
    int $releases,
    bool $released,
): bool {
    return $first !== null
        && $escaped === $first
        && $evidence !== null
        && $receipt !== null
        && $evidence->settlement === $receipt
        && $evidence->verifiedTargetExecuteDuplicate
        && $receipt->disposition === Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum::IdleConfirmed
        && $receipt->transactionOutcome === Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum::RolledBack
        && $stopped
        && $acquired
        && $releases === 1
        && $released;
}
