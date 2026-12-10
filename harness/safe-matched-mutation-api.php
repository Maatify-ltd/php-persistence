<?php

declare(strict_types=1);

use ConsumerHarness\SafeMatchedMutation\DuplicateCatalogLabel;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/DuplicateCatalogLabel.php';

function matchedAssert(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

function matchedEnvironment(string $name): string
{
    $value = getenv('PHP_PERSISTENCE_IT_' . $name);
    if (!is_string($value) || $value === '') {
        throw new RuntimeException('Missing consumer database field: ' . $name);
    }

    return $value;
}

function matchedConnection(int $errorMode = PDO::ERRMODE_EXCEPTION): PDO
{
    $options = [
        PDO::ATTR_ERRMODE => $errorMode,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
        Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
        Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => true,
    ];

    return new PDO(
        'mysql:host=' . matchedEnvironment('HOST') . ';port=' . matchedEnvironment('PORT') . ';dbname=' . matchedEnvironment('DATABASE'),
        matchedEnvironment('USER'),
        matchedEnvironment('PASSWORD'),
        $options,
    );
}

function matchedScalar(PDO $pdo, string $sql): mixed
{
    $statement = $pdo->query($sql);
    if (!$statement instanceof PDOStatement) {
        throw new RuntimeException('Cannot execute a consumer fixture read.');
    }
    $value = $statement->fetchColumn();
    matchedAssert($statement->closeCursor(), 'Cannot close a consumer fixture read');

    return $value;
}

function matchedLock(PDO $pdo, string $lock, int $timeout = 0): void
{
    matchedAssert(in_array(matchedScalar($pdo, "SELECT GET_LOCK('$lock', $timeout)"), [1, '1'], true), 'Host must acquire its named lock');
}

function matchedReleaseLock(PDO $pdo, string $lock): void
{
    matchedAssert(in_array(matchedScalar($pdo, "SELECT RELEASE_LOCK('$lock')"), [1, '1'], true), 'Named lock release was not confirmed');
}

function matchedSession(PDO $pdo): int
{
    $session = matchedScalar($pdo, 'SELECT CONNECTION_ID()');
    if (!is_int($session) || $session < 1) {
        throw new RuntimeException('Expected the fixture connection ID');
    }

    return $session;
}

/**
 * Captures the receipt before returning to the outer owner, including when the
 * runtime rethrows a Host error. This adapter never submits follow-up SQL.
 *
 * @param array<string, int|string> $assignments
 * @return array{matched: ?bool, error: ?Throwable, settlement: MatchedMutationSettlementDTO, changesLabel: bool}
 */
function matchedAdapter(PDO $pdo, SafeMatchedMutationPlan $plan, int $key, array $assignments, Ownership $ownership): array
{
    $attempt = new Attempt();
    $matched = null;
    $error = null;
    try {
        $matched = $attempt->run($pdo, $plan, $key, $assignments, $ownership);
    } catch (Throwable $failure) {
        $error = $failure;
    }
    $settlement = $attempt->settlement();
    if ($settlement === null) {
        throw new LogicException('The public attempt did not provide a settlement', 0, $error);
    }

    return [
        'matched' => $matched,
        'error' => $error,
        'settlement' => $settlement,
        'changesLabel' => array_key_exists('label', $assignments),
    ];
}

/**
 * Only the domain's label UPDATE can mean duplicate catalog label. Driver
 * provenance comes from the receipt even when a handler throws PDOException.
 */
function matchedLabelFailure(?Throwable $failure, MatchedMutationSettlementDTO $settlement, bool $changesLabel): ?Throwable
{
    if (!$changesLabel || $settlement->failureStage !== Stage::Update
        || $settlement->sqlState !== '23000' || $settlement->driverCode !== 1062) {
        return $failure;
    }

    if ($failure instanceof MatchedMutationExecutionException) {
        // Match the domain's PDOException cause contract for a driver false
        // return, backed by the captured diagnostics and the original failure.
        $driverCause = new PDOException($failure->getMessage(), $settlement->driverCode, $failure);
        $driverCause->errorInfo = [$settlement->sqlState, $settlement->driverCode, null];
        $failure = $driverCause;
    }

    return $failure instanceof PDOException ? new DuplicateCatalogLabel('Duplicate catalog label', 0, $failure) : $failure;
}

/**
 * Models the actual outer owner. A receipt with no clearance blocks all
 * further SQL. Fallback policy separately retires a connection after any work
 * or lock-release error, even if the attempt proved the session healthy.
 *
 * @param array{matched: ?bool, error: ?Throwable, settlement: MatchedMutationSettlementDTO, changesLabel: bool} $attempt
 * @return array{failure: ?Throwable, cleanupFailure: ?Throwable, reusable: bool, commands: list<string>}
 */
function finishMatchedFallback(PDO $pdo, array $attempt, Ownership $ownership, string $releaseName): array
{
    $settlement = $attempt['settlement'];
    $expected = $ownership === Ownership::Owned ? Disposition::IdleConfirmed : Disposition::HostActiveConfirmed;
    $commands = [];
    $cleanupFailure = null;
    if ($settlement->disposition === $expected) {
        try {
            $commands[] = 'release-named-lock';
            matchedReleaseLock($pdo, $releaseName);
            if ($ownership === Ownership::JoinHost) {
                if ($attempt['error'] === null) {
                    $commands[] = 'commit';
                    matchedAssert($pdo->commit(), 'Host failed to commit');
                } else {
                    $commands[] = 'rollback';
                    matchedAssert($pdo->rollBack(), 'Host failed to roll back');
                }
            }
        } catch (Throwable $failure) {
            $cleanupFailure = $failure;
        }
    }

    return [
        'failure' => matchedLabelFailure($attempt['error'], $settlement, $attempt['changesLabel']) ?? $cleanupFailure,
        'cleanupFailure' => $cleanupFailure,
        'reusable' => $settlement->disposition === $expected && $attempt['error'] === null && $cleanupFailure === null,
        'commands' => $commands,
    ];
}

function verifyMatchedResults(PDO $observer, SafeMatchedMutationPlan $plan, string $table, string $lock): void
{
    foreach ([Ownership::Owned, Ownership::JoinHost] as $ownership) {
        $caller = matchedConnection();
        $joined = $ownership === Ownership::JoinHost;
        $expectedDisposition = $joined ? Disposition::HostActiveConfirmed : Disposition::IdleConfirmed;
        $missingTransaction = $joined ? Transaction::HostActive : Transaction::RolledBack;
        $successTransaction = $joined ? Transaction::HostActive : Transaction::Committed;
        $successEffect = $joined ? Effect::PendingHost : Effect::Committed;

        matchedLock($caller, $lock);
        if ($joined) {
            matchedAssert($caller->beginTransaction(), 'Host must begin the missing-key transaction');
        }
        $missing = matchedAdapter($caller, $plan, 999, ['label' => 'ignored'], $ownership);
        matchedAssert($missing['matched'] === false && $missing['error'] === null, 'Missing target must return false');
        matchedAssert(
            $missing['settlement']->operationOutcome === Effect::NoMatch
                && $missing['settlement']->transactionOutcome === $missingTransaction
                && $missing['settlement']->disposition === $expectedDisposition,
            'Missing target must settle with the selected transaction owner',
        );
        $outer = finishMatchedFallback($caller, $missing, $ownership, $lock);
        $expectedCommands = $joined ? ['release-named-lock', 'commit'] : ['release-named-lock'];
        matchedAssert($outer['reusable'] && $outer['commands'] === $expectedCommands, 'Missing target permits normal outer completion');
        matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=999") === false, 'Missing target created no row');

        matchedLock($caller, $lock);
        if ($joined) {
            matchedAssert($caller->beginTransaction(), 'Host must begin the matched transaction');
            $caller->exec("INSERT INTO $table VALUES (3, 30, 'kept_marker', 1)");
        }
        $matched = matchedAdapter($caller, $plan, 10, ['label' => 'committed'], $ownership);
        matchedAssert($matched['matched'] === true && $matched['error'] === null, 'Accepted UPDATE must return true');
        matchedAssert(
            $matched['settlement']->operationOutcome === $successEffect
                && $matched['settlement']->transactionOutcome === $successTransaction
                && $matched['settlement']->disposition === $expectedDisposition,
            'Accepted UPDATE must distinguish pending Host work from an owned commit',
        );
        $beforeOuter = $joined ? 'original' : 'committed';
        matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=10") === $beforeOuter, 'Observer must distinguish pending from committed');
        $outer = finishMatchedFallback($caller, $matched, $ownership, $lock);
        matchedAssert($outer['reusable'] && $outer['commands'] === $expectedCommands, 'Only a confirmed Host transaction receives an outer commit');
        matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=10") === 'committed', 'Observer sees the matched update');
        if ($joined) {
            matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=30") === 'kept_marker', 'Host commit kept its earlier marker');
        }
        $observer->exec("UPDATE $table SET label='original' WHERE catalog_id=10");
        $observer->exec("DELETE FROM $table WHERE catalog_id=30");
    }
}

/** Compares exception and false-return diagnostics using the same real UPDATEs. */
function verifyMatchedDiagnostics(PDO $observer, SafeMatchedMutationPlan $plan, string $table, string $lock): void
{
    $database = matchedEnvironment('DATABASE');
    $control = $observer->prepare("UPDATE `$database`.`$table` SET `label` = :value0, `parent_id` = :value1 WHERE `catalog_id` = :key");
    if (!$control instanceof PDOStatement) {
        throw new RuntimeException('Server must prepare the foreign-key control');
    }
    $foreignKeyCode = null;
    try {
        $control->bindValue(':value0', 'original', PDO::PARAM_STR);
        $control->bindValue(':value1', 999, PDO::PARAM_INT);
        $control->bindValue(':key', 10, PDO::PARAM_INT);
        $control->execute();
    } catch (PDOException $failure) {
        $foreignKeyCode = $failure->errorInfo[1] ?? null;
        matchedAssert(($failure->errorInfo[0] ?? null) === '23000', 'Expected a real foreign-key SQLSTATE');
    } finally {
        matchedAssert($control->closeCursor(), 'Server must close the foreign-key control');
    }
    if ($foreignKeyCode !== 1216 && $foreignKeyCode !== 1452) {
        throw new RuntimeException('Expected the foreign-key code emitted by this server');
    }

    foreach ([PDO::ERRMODE_EXCEPTION, PDO::ERRMODE_SILENT, PDO::ERRMODE_WARNING] as $mode) {
        foreach ([1062 => ['label' => 'taken'], $foreignKeyCode => ['label' => 'original', 'parent_id' => 999]] as $code => $assignments) {
            $caller = matchedConnection($mode);
            matchedLock($caller, $lock);
            matchedAssert($caller->beginTransaction(), 'Host must begin the diagnostic transaction');
            matchedAssert($caller->exec("INSERT INTO $table VALUES (3, 30, 'marker', 1)") === 1, 'Host must write its earlier marker');
            $warnings = 0;
            set_error_handler(static function () use (&$warnings): bool {
                ++$warnings;

                return true;
            }, E_WARNING);
            try {
                $attempt = matchedAdapter($caller, $plan, 10, $assignments, Ownership::JoinHost);
            } finally {
                restore_error_handler();
            }

            $receipt = $attempt['settlement'];
            matchedAssert(
                $attempt['matched'] === null && $receipt->failureStage === Stage::Update
                    && $receipt->sqlState === '23000' && $receipt->driverCode === $code
                    && $receipt->operationOutcome === Effect::LocalUndone
                    && $receipt->transactionOutcome === Transaction::HostActive
                    && $receipt->disposition === Disposition::HostActiveConfirmed,
                'Receipt must retain the first UPDATE diagnostic and local undo',
            );
            $isDuplicate = $code === 1062;
            matchedAssert(matchedScalar($caller, "SELECT label FROM $table WHERE catalog_id=30") === 'marker', 'Local undo preserved earlier Host work');
            matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=30") === false, 'Earlier Host work remains private before rollback');
            $outer = finishMatchedFallback($caller, $attempt, Ownership::JoinHost, $lock);
            $failure = $outer['failure'];
            if ($isDuplicate) {
                matchedAssert($failure instanceof DuplicateCatalogLabel, 'Only a proven duplicate label may be translated');
                $cause = $failure?->getPrevious();
                matchedAssert(
                    $cause instanceof PDOException && ($cause->errorInfo[0] ?? null) === '23000' && ($cause->errorInfo[1] ?? null) === 1062,
                    'Domain duplicate must keep the actual driver diagnostics',
                );
                matchedAssert(
                    $mode === PDO::ERRMODE_EXCEPTION
                        ? $cause === $attempt['error']
                        : $attempt['error'] instanceof MatchedMutationExecutionException && $cause?->getPrevious() === $attempt['error'],
                    'Duplicate cause must keep the original throw or false-return failure',
                );
            } else {
                matchedAssert(
                    $failure === $attempt['error']
                        && ($mode === PDO::ERRMODE_EXCEPTION ? $failure instanceof PDOException : $failure instanceof MatchedMutationExecutionException),
                    'A foreign-key failure must retain its original failure, without duplicate mapping',
                );
            }
            matchedAssert($warnings === ($mode === PDO::ERRMODE_WARNING ? 1 : 0), 'Expected the selected driver warning behavior');
            matchedAssert(
                !$outer['reusable'] && $outer['cleanupFailure'] === null && $outer['commands'] === ['release-named-lock', 'rollback'],
                'Confirmed release and Host rollback still retire the failed guarded operation',
            );
            matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=10") === 'original', 'Failed UPDATE did not change the target');
            matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=30") === false, 'Only outer rollback ended the marker');
            matchedAssert(matchedScalar($observer, "SELECT IS_FREE_LOCK('$lock')") === 1, 'Confirmed release freed the named lock');
            unset($caller, $attempt, $outer, $failure, $cause);
        }
    }

    $caller = matchedConnection(PDO::ERRMODE_WARNING);
    matchedLock($caller, $lock);
    matchedAssert($caller->beginTransaction(), 'Host must begin the throwing-handler transaction');
    $handlerError = new PDOException('Host warning handler failed');
    $handlerError->errorInfo = ['23000', 1062, 'Unproven handler diagnostic'];
    set_error_handler(static function () use ($handlerError): never {
        throw $handlerError;
    }, E_WARNING);
    try {
        $attempt = matchedAdapter($caller, $plan, 10, ['label' => 'original', 'parent_id' => 999], Ownership::JoinHost);
    } finally {
        restore_error_handler();
    }
    matchedAssert(
        $attempt['error'] === $handlerError && $attempt['settlement']->failureStage === Stage::Update
            && $attempt['settlement']->sqlState === null && $attempt['settlement']->driverCode === null,
        'A warning handler PDOException does not prove driver provenance',
    );
    $outer = finishMatchedFallback($caller, $attempt, Ownership::JoinHost, $lock);
    matchedAssert(
        $outer['failure'] === $handlerError && !$outer['reusable'] && $outer['commands'] === ['release-named-lock', 'rollback'],
        'Adapter must preserve the handler error unchanged even when it claims duplicate label',
    );
}

/**
 * Proves that a failed named-lock release is a separate, later fact from the
 * attempt's receipt, and that it never rewrites the first failure.
 *
 * The attempt runs and settles first, and its receipt must already state what
 * happened to the work. The outer owner's release is then pointed at an unused
 * lock name, so the server returns no acknowledgment while the observer
 * verifies that the real lock is still held by the session. The proof requires
 * that no outer commit, rollback or later use is allowed, that a work error
 * stays the primary failure when there is one, and that a standalone release
 * failure is observable. The observer also proves the committed or pending
 * distinction, and that the outer owner disposes of the PDO and its aliases.
 */
function verifyMatchedReleaseFailure(
    PDO $observer,
    SafeMatchedMutationPlan $plan,
    string $table,
    string $lock,
    Ownership $ownership,
    string $label,
    Effect $effect,
): void {
    $absentLock = $lock . '_absent';
    matchedAssert(matchedScalar($observer, "SELECT IS_FREE_LOCK('$absentLock')") === 1, 'Fixture release fault requires a free alternate name');
    $caller = matchedConnection();
    matchedLock($caller, $lock);
    $session = matchedSession($caller);
    $joined = $ownership === Ownership::JoinHost;
    if ($joined) {
        matchedAssert($caller->beginTransaction(), 'Host must begin the release-failure transaction');
        matchedAssert($caller->exec("INSERT INTO $table VALUES (3, 30, 'pending_marker', 1)") === 1, 'Host must write its earlier marker');
    }
    $attempt = matchedAdapter($caller, $plan, 10, ['label' => $label], $ownership);
    $receipt = $attempt['settlement'];
    $expectedDisposition = $joined ? Disposition::HostActiveConfirmed : Disposition::IdleConfirmed;
    $expectedTransaction = $joined ? Transaction::HostActive : Transaction::Committed;
    $workFailed = $effect === Effect::LocalUndone;
    matchedAssert(
        $receipt->operationOutcome === $effect && $receipt->disposition === $expectedDisposition
            && $receipt->transactionOutcome === $expectedTransaction,
        'Runtime receipt must state what happened before lock release',
    );
    matchedAssert($attempt['matched'] === ($workFailed ? null : true), 'Runtime outcome must precede the release fault');
    if ($joined) {
        $localLabel = $workFailed ? 'original' : $label;
        matchedAssert(matchedScalar($caller, "SELECT label FROM $table WHERE catalog_id=10") === $localLabel, 'Host sees the pending write or confirmed local undo');
        matchedAssert(matchedScalar($caller, "SELECT label FROM $table WHERE catalog_id=30") === 'pending_marker', 'Earlier Host work remains pending before the release fault');
    }
    // The server receives RELEASE_LOCK with an unused name and returns no
    // acknowledgment. The observer verifies the actual lock is still held.
    $outer = finishMatchedFallback($caller, $attempt, $ownership, $absentLock);
    matchedAssert(
        !$outer['reusable'] && $outer['cleanupFailure'] instanceof RuntimeException
            && $outer['cleanupFailure']->getMessage() === 'Named lock release was not confirmed'
            && $outer['commands'] === ['release-named-lock'],
        'A release fault must forbid any outer commit, rollback or subsequent use',
    );
    if ($workFailed) {
        matchedAssert(
            $outer['failure'] instanceof DuplicateCatalogLabel && $outer['failure']->getPrevious() === $attempt['error'],
            'A secondary release failure cannot replace the original work error',
        );
    } else {
        matchedAssert($outer['failure'] === $outer['cleanupFailure'], 'A standalone release fault must be observable');
    }
    $visible = $joined ? 'original' : 'committed';
    matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=10") === $visible, 'Observer must retain the known committed or pending distinction');
    matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=30") === false, 'Host marker was not committed');
    matchedAssert(matchedScalar($observer, "SELECT IS_USED_LOCK('$lock')") === $session, 'No successful release or reassignment may be inferred');

    $reference = WeakReference::create($caller);
    unset($caller, $attempt, $outer);
    gc_collect_cycles();
    matchedAssert($reference->get() === null, 'Outer owner must dispose of the PDO and its aliases');
    matchedLock($observer, $lock, 2);
    matchedReleaseLock($observer, $lock);
    matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=10") === $visible, 'Disposal must leave the committed write and abandon a pending write');
    matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=30") === false, 'Disposal did not publish Host work');
    $observer->exec("UPDATE $table SET label='original' WHERE catalog_id=10");
}

function verifyMatchedUnsafeDisposition(PDO $observer, SafeMatchedMutationPlan $plan, string $table, string $lock): void
{
    $caller = matchedConnection();
    matchedLock($caller, $lock);
    $session = matchedSession($caller);
    matchedAssert($caller->beginTransaction(), 'Host must begin the unsafe-path transaction');
    $caller->exec("INSERT INTO $table VALUES (3, 30, 'lost_marker', 1)");
    $observer->exec("KILL CONNECTION $session");
    foreach ([Disposition::DiscardRequired, Disposition::NoAccess] as $expected) {
        $attempt = matchedAdapter($caller, $plan, 10, ['label' => 'must_not_apply'], Ownership::JoinHost);
        matchedAssert($attempt['settlement']->disposition === $expected, 'Lost session must be retired and subsequent access refused');
        $outer = finishMatchedFallback($caller, $attempt, Ownership::JoinHost, $lock);
        matchedAssert(
            $outer['failure'] instanceof Throwable && $outer['failure'] === $attempt['error']
                && !$outer['reusable'] && $outer['commands'] === [],
            'Unsafe disposition must stop outer SQL and preserve the error',
        );
    }
    matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=10") === 'original', 'Unsafe path did not change the target');
    matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=30") === false, 'Lost transaction did not publish the marker');
    matchedLock($observer, $lock, 2);
    matchedReleaseLock($observer, $lock);
}

$observer = matchedConnection();
$observer->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$table = 'consumer_matched_' . bin2hex(random_bytes(5));
$parent = $table . '_parent';
$lock = 'consumer_matched_' . bin2hex(random_bytes(5));
$plan = new SafeMatchedMutationPlan(matchedEnvironment('DATABASE'), $table, 'catalog_id', ['label', 'parent_id']);

try {
    $observer->exec("CREATE TABLE $parent (id INT PRIMARY KEY) ENGINE=InnoDB");
    $observer->exec("CREATE TABLE $table (
        id INT PRIMARY KEY, catalog_id INT NOT NULL UNIQUE, label VARCHAR(32) NOT NULL UNIQUE,
        parent_id INT NOT NULL, FOREIGN KEY(parent_id) REFERENCES $parent(id)
    ) ENGINE=InnoDB");
    $observer->exec("INSERT INTO $parent VALUES (1)");
    $observer->exec("INSERT INTO $table VALUES (1, 10, 'original', 1), (2, 20, 'taken', 1)");
    verifyMatchedResults($observer, $plan, $table, $lock);
    verifyMatchedDiagnostics($observer, $plan, $table, $lock);
    verifyMatchedReleaseFailure($observer, $plan, $table, $lock, Ownership::Owned, 'committed', Effect::Committed);
    verifyMatchedReleaseFailure($observer, $plan, $table, $lock, Ownership::JoinHost, 'pending', Effect::PendingHost);
    verifyMatchedReleaseFailure($observer, $plan, $table, $lock, Ownership::JoinHost, 'taken', Effect::LocalUndone);
    verifyMatchedUnsafeDisposition($observer, $plan, $table, $lock);
} finally {
    $observer->exec("DROP TABLE IF EXISTS $table");
    $observer->exec("DROP TABLE IF EXISTS $parent");
}

echo "SAFE MATCHED MUTATION PUBLIC API OK\n";
