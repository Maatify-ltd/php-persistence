<?php

declare(strict_types=1);

/*
 * Shared fixture teardown of the installed consumer scenarios that hold more than one Host session. The same rules as
 * the bound root harness's cleanup: a strict session identity read under the Host's own authority before any fixture
 * work, a canonical count with an acknowledged cursor release for each session-end read, an acknowledged DROP, and a
 * cleanup outcome that never throws so it can never replace a first failure. Consumer test code only, never library code.
 */

function fixtureAssert(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

/** One single-value read with an acknowledged cursor release; anything else fails. */
function fixtureValue(PDO $pdo, string $sql): string
{
    $statement = $pdo->query($sql);
    if (!$statement instanceof PDOStatement) {
        throw new RuntimeException('Cannot execute a consumer fixture read.');
    }
    $value = $statement->fetchColumn();
    fixtureAssert($statement->closeCursor() && (is_string($value) || is_int($value)), 'Cannot read a consumer fixture value');

    return (string) $value;
}

/** The exact server session of a Host connection, registered before any fixture work; a non-canonical id fails. */
function fixtureSessionId(PDO $pdo): string
{
    $session = fixtureValue($pdo, 'SELECT CONNECTION_ID()');
    fixtureAssert(preg_match('/\A[1-9][0-9]*\z/', $session) === 1, 'Invalid consumer fixture session identity');

    return $session;
}

/** Whether the observer positively reads a canonical zero for the session, each read with an acknowledged cursor release. */
function fixtureSessionEnded(PDO $observer, string $session): bool
{
    if (preg_match('/\A[1-9][0-9]*\z/', $session) !== 1) {
        return false;
    }
    for ($attempt = 0; $attempt < 30; ++$attempt) {
        gc_collect_cycles();
        try {
            $count = fixtureValue($observer, 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ' . $session);
        } catch (Throwable) {
            return false;
        }
        if (preg_match('/\A(?:0|[1-9][0-9]*)\z/', $count) !== 1) {
            return false;
        }
        if ($count === '0') {
            return true;
        }
        usleep(100_000);
    }

    return false;
}

/**
 * Cleanup of a consumer fixture. It never throws, and it sends DDL only for a fixture this run created, after a
 * completed run with every registered Host session proven ended, then requires an acknowledged DROP. A failed or
 * incomplete run sends nothing at all, not even a session read.
 *
 * @param list<string> $sessions
 *
 * @return string 'dropped' or the reason the fixture is left to the disposable database
 */
function fixtureCleanup(PDO $observer, string $table, array $sessions, bool $created, bool $completed): string
{
    if (!$created) {
        return 'the fixture was not created by this run';
    }
    if (!$completed) {
        return 'the run did not complete';
    }
    if ($sessions === []) {
        return 'no Host session was registered';
    }
    try {
        foreach ($sessions as $session) {
            if (!fixtureSessionEnded($observer, $session)) {
                return 'a Host session is not proven ended';
            }
        }

        return $observer->exec("DROP TABLE $table") === false ? 'the DROP was not acknowledged' : 'dropped';
    } catch (Throwable) {
        return 'the cleanup failed';
    }
}

/**
 * A composite scenario's one expected failure, decided from the actual tracked facts only: the escaping Throwable is
 * exactly the tracked operation's first, `failureOf()` maps it to that operation's same historical receipt, the failure
 * is the verified intended duplicate key (DEC-052 E1), its own rollback and idle end are confirmed, the owner is
 * stopped, the trusted acquisition was affirmative and the qualified release ran exactly once and completed
 * affirmatively with its cursor closed. Anything else is not expected: the caller rethrows the exact escaping Throwable.
 */
function compositeFailureExpected(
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
