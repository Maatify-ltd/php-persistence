<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO as Settlement;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException as Failure;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationExecution as Execution;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/** Covers deterministic failures at the driver boundary, including cases real servers cannot reliably inject. */
final class MatchedMutationExecutionTest extends TestCase
{
    /** @return iterable<string, array{Ownership, int, bool, int, Effect, Transaction, Disposition, list<string>}> */
    public static function normalSettlements(): iterable
    {
        yield 'owned changed' => [Ownership::Owned, 1, true, 1, Effect::Committed, Transaction::Committed, Disposition::IdleConfirmed, ['begin', 'commit']];
        yield 'owned no-op changed-row mode' => [Ownership::Owned, 1, true, 0, Effect::Committed, Transaction::Committed, Disposition::IdleConfirmed, ['begin', 'commit']];
        yield 'owned absent' => [Ownership::Owned, 1, false, 0, Effect::NoMatch, Transaction::RolledBack, Disposition::IdleConfirmed, ['begin', 'rollback']];
        yield 'host matched' => [Ownership::JoinHost, 1, true, 1, Effect::PendingHost, Transaction::HostActive, Disposition::HostActiveConfirmed, ['savepoint', 'release']];
        yield 'host autocommit off matched' => [Ownership::JoinHost, 0, true, 0, Effect::PendingHost, Transaction::HostActive, Disposition::HostActiveConfirmed, ['savepoint', 'release']];
        yield 'host absent' => [Ownership::JoinHost, 1, false, 0, Effect::NoMatch, Transaction::HostActive, Disposition::HostActiveConfirmed, ['savepoint', 'rollback-to', 'release']];
    }

    /** @param list<string> $controls */
    #[DataProvider('normalSettlements')]
    public function testNormalResultExitsOnlyAfterSettlingTheCorrectBoundary(
        Ownership $ownership,
        int $autocommit,
        bool $match,
        int $affected,
        Effect $effect,
        Transaction $transaction,
        Disposition $disposition,
        array $controls,
    ): void {
        $pdo = new MatchedMutationScriptedPdo(active: $ownership === Ownership::JoinHost);
        $pdo->autocommit = $autocommit;
        $pdo->rows = $match ? [['7']] : [];
        $pdo->affected = $affected;
        $execution = new Execution($pdo);
        self::assertNull($execution->settlement());

        self::assertSame($match, self::runAttempt($execution, $ownership));
        self::assertSettlement($execution, $effect, $transaction, $disposition);
        self::assertSame($controls, self::controls($pdo));
        self::assertSame($ownership === Ownership::JoinHost, $pdo->inTransaction());
        self::assertCount($match ? 2 : 1, $pdo->workloadSql);
        self::assertMatchesRegularExpression('/\ASELECT .+ FROM `fixture`\.`ledger` WHERE `scope_id` = :key FOR UPDATE\z/', $pdo->workloadSql[0]);
        self::assertSame([[7, PDO::PARAM_INT]], array_values($pdo->workloadStatements['read']->bindings));
        self::assertCount($match ? 2 : 1, array_filter($pdo->calls, static fn(string $call): bool => $call === 'fetch:read'));
        if ($match) {
            self::assertMatchesRegularExpression('/\AUPDATE `fixture`\.`ledger` SET .+ WHERE `scope_id` = :key\z/', $pdo->workloadSql[1]);
            $update = $pdo->workloadStatements['update'];
            self::assertCount(5, $update->bindings);
            self::assertContains([7, PDO::PARAM_INT], $update->bindings);
            self::assertContains(['target', PDO::PARAM_STR], $update->bindings);
            self::assertContains([null, PDO::PARAM_NULL], $update->bindings);
            self::assertContains([true, PDO::PARAM_BOOL], $update->bindings);
            self::assertContains([19, PDO::PARAM_INT], $update->bindings);
            $readClosed = array_search('close:read', $pdo->calls, true);
            $writeStarted = array_search('prepare:update', $pdo->calls, true);
            self::assertIsInt($readClosed);
            self::assertIsInt($writeStarted);
            self::assertLessThan($writeStarted, $readClosed);
        }
        if ($ownership === Ownership::JoinHost) {
            $savepoint = $pdo->controlSql[0];
            self::assertMatchesRegularExpression('/\ASAVEPOINT maatify_persistence_sp_[a-f0-9]{32}\z/', $savepoint);
            self::assertSame("RELEASE $savepoint", $pdo->controlSql[count($controls) - 1]);
            if (!$match) {
                self::assertSame("ROLLBACK TO $savepoint", $pdo->controlSql[1]);
            }
        }
    }

    /** @return iterable<string, array{Ownership, bool, string, Stage, Effect, Transaction, list<string>}> */
    public static function unacknowledgedControls(): iterable
    {
        yield 'BEGIN false' => [Ownership::Owned, true, 'begin', Stage::Begin, Effect::NotRun, Transaction::Unknown, ['begin']];
        yield 'SAVEPOINT false' => [Ownership::JoinHost, true, 'savepoint', Stage::Savepoint, Effect::NotRun, Transaction::Unknown, ['savepoint']];
        yield 'COMMIT false' => [Ownership::Owned, true, 'commit', Stage::Commit, Effect::Unknown, Transaction::Unknown, ['begin', 'commit']];
        yield 'ROLLBACK false' => [Ownership::Owned, false, 'rollback', Stage::Rollback, Effect::NoMatch, Transaction::Unknown, ['begin', 'rollback']];
        yield 'ROLLBACK TO false' => [Ownership::JoinHost, false, 'rollback-to', Stage::RollbackTo, Effect::NoMatch, Transaction::Unknown, ['savepoint', 'rollback-to']];
        yield 'RELEASE after local rollback false' => [Ownership::JoinHost, false, 'release', Stage::Release, Effect::NoMatch, Transaction::Unknown, ['savepoint', 'rollback-to', 'release']];
    }

    /** @param list<string> $controls */
    #[DataProvider('unacknowledgedControls')]
    public function testUnacknowledgedControlKeepsOriginalNumericDiagnosticBeforeAnyCleanup(
        Ownership $ownership,
        bool $match,
        string $fault,
        Stage $stage,
        Effect $effect,
        Transaction $transaction,
        array $controls,
    ): void {
        $pdo = new MatchedMutationScriptedPdo(active: $ownership === Ownership::JoinHost);
        $pdo->rows = $match ? [[7]] : [];
        $pdo->faults[$fault] = false;
        $execution = new Execution($pdo);

        $failure = self::thrown(fn() => self::runAttempt($execution, $ownership));
        self::assertInstanceOf(Failure::class, $failure);
        self::assertSame($stage, $failure->failureStage);
        self::assertSame('HY000', $failure->sqlState);
        self::assertSame(2013, $failure->driverCode);
        self::assertStringNotContainsString('pdo diagnostic must not leak', $failure->getMessage());
        self::assertSettlement($execution, $effect, $transaction, Disposition::DiscardRequired, $stage, 'HY000', 2013);
        self::assertSame($controls, self::controls($pdo));
        if ($stage === Stage::Begin || $stage === Stage::Savepoint) {
            self::assertSame([], $pdo->workloadSql);
        }
    }

    /** @return iterable<string, array{bool, string, Effect, Transaction}> */
    public static function acknowledgedEndControls(): iterable
    {
        yield 'confirmed COMMIT then probe failure' => [true, 'commit', Effect::Committed, Transaction::Committed];
        yield 'confirmed ROLLBACK then probe failure' => [false, 'rollback', Effect::NoMatch, Transaction::RolledBack];
    }

    #[DataProvider('acknowledgedEndControls')]
    public function testAcknowledgedOwnedEndSurvivesPostControlFailure(
        bool $match,
        string $end,
        Effect $effect,
        Transaction $transaction,
    ): void {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = $match ? [[7]] : [];
        $pdo->faults["query:probe after $end"] = false;
        $execution = new Execution($pdo);

        self::assertInstanceOf(Failure::class, self::thrown(fn() => self::runAttempt($execution, Ownership::Owned)));
        self::assertSettlement($execution, $effect, $transaction, Disposition::DiscardRequired, Stage::Confirmation, 'HY000', 2013);
        self::assertSame(['begin', $end], self::controls($pdo));
    }

    /** @return iterable<string, array{Ownership, bool, string, Effect, list<string>, int}> */
    public static function acknowledgedWindowControls(): iterable
    {
        yield 'acknowledged owned START then failed probe' => [Ownership::Owned, true, 'begin', Effect::NotRun, ['begin'], 0];
        yield 'acknowledged SAVEPOINT then failed probe' => [Ownership::JoinHost, true, 'savepoint', Effect::NotRun, ['savepoint'], 0];
        yield 'acknowledged RELEASE after update then failed probe' => [Ownership::JoinHost, true, 'release', Effect::Unknown, ['savepoint', 'release'], 2];
        yield 'acknowledged ROLLBACK TO after absence then failed probe' => [Ownership::JoinHost, false, 'rollback-to', Effect::NoMatch, ['savepoint', 'rollback-to'], 1];
    }

    /** @param list<string> $controls */
    #[DataProvider('acknowledgedWindowControls')]
    public function testNoAdditionalControlOrWorkIsSentWhenAnAcknowledgedWindowCannotBeConfirmed(
        Ownership $ownership,
        bool $match,
        string $control,
        Effect $effect,
        array $controls,
        int $workloadStatements,
    ): void {
        $pdo = new MatchedMutationScriptedPdo(active: $ownership === Ownership::JoinHost);
        $pdo->rows = $match ? [[7]] : [];
        $pdo->faults["query:probe after $control"] = false;
        $execution = new Execution($pdo);

        self::assertInstanceOf(Failure::class, self::thrown(fn() => self::runAttempt($execution, $ownership)));
        self::assertSettlement($execution, $effect, Transaction::Unknown, Disposition::DiscardRequired, Stage::Confirmation, 'HY000', 2013);
        self::assertSame($controls, self::controls($pdo));
        self::assertCount($workloadStatements, $pdo->workloadSql);
    }

    /** @return iterable<string, array{string, Stage, string, int}> */
    public static function recoverableDriverFailures(): iterable
    {
        yield 'read prepare' => ['prepare:read', Stage::Read, '42000', 1064];
        yield 'read bind' => ['bind:read', Stage::Read, '23000', 1062];
        yield 'read execute' => ['execute:read', Stage::Read, '23000', 1062];
        yield 'read first fetch' => ['fetch:read:1', Stage::Read, '23000', 1062];
        yield 'read EOF error' => ['fetch:read:2', Stage::Read, '23000', 1062];
        yield 'write prepare' => ['prepare:update', Stage::Update, '42000', 1064];
        yield 'write bind' => ['bind:update', Stage::Update, '23000', 1062];
        yield 'write execute' => ['execute:update', Stage::Update, '23000', 1062];
    }

    #[DataProvider('recoverableDriverFailures')]
    public function testDriverDiagnosticIsCapturedAtThePointOfFailure(
        string $fault,
        Stage $stage,
        string $sqlState,
        int $driverCode,
    ): void {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->faults[$fault] = false;
        $pdo->diagnostic = ['42000', 1064, 'pdo diagnostic must not leak'];
        $execution = new Execution($pdo);

        $failure = self::thrown(fn() => self::runAttempt($execution, Ownership::JoinHost));
        self::assertInstanceOf(Failure::class, $failure);
        self::assertSame($stage, $failure->failureStage);
        self::assertSame($sqlState, $failure->sqlState);
        self::assertSame($driverCode, $failure->driverCode);
        foreach (['pdo diagnostic must not leak', 'statement diagnostic must not leak'] as $message) {
            self::assertStringNotContainsString($message, $failure->getMessage());
            self::assertStringNotContainsString($message, json_encode($execution->settlement(), JSON_THROW_ON_ERROR));
        }
        self::assertSettlement(
            $execution,
            $fault === 'execute:update' ? Effect::LocalUndone : Effect::NoWrite,
            Transaction::HostActive,
            Disposition::HostActiveConfirmed,
            $stage,
            $sqlState,
            $driverCode,
        );
        self::assertSame(['savepoint', 'rollback-to', 'release'], self::controls($pdo));
        self::assertSame($stage === Stage::Read ? 1 : 2, count($pdo->workloadSql));
    }

    public function testAcknowledgedUndoRemainsKnownWhenReleaseFailsAfterThePrimaryWriteFailure(): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->errorMode = PDO::ERRMODE_EXCEPTION;
        $primary = new PDOException('write failed');
        $primary->errorInfo = ['23000', 1452, 'foreign-key fixture'];
        $pdo->faults['execute:update'] = $primary;
        $pdo->faults['release'] = new RuntimeException('cleanup failed');
        $execution = new Execution($pdo);

        self::assertSame($primary, self::thrown(fn() => self::runAttempt($execution, Ownership::JoinHost)));
        self::assertSettlement($execution, Effect::LocalUndone, Transaction::Unknown, Disposition::DiscardRequired, Stage::Update, '23000', 1452);
        self::assertSame(['savepoint', 'rollback-to', 'release'], self::controls($pdo));
    }

    public function testThrowingHandlerIsPreservedDuringSavepointControlWithoutInventingDriverCode(): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->errorMode = PDO::ERRMODE_WARNING;
        $primary = new InvalidTransactionConfigurationException('warning handler threw this object');
        $pdo->faults['savepoint'] = $primary;
        $execution = new Execution($pdo);

        self::assertSame($primary, self::thrown(fn() => self::runAttempt($execution, Ownership::JoinHost)));
        self::assertSettlement($execution, Effect::NotRun, Transaction::Unknown, Disposition::DiscardRequired, Stage::Savepoint);
        self::assertSame(['savepoint'], self::controls($pdo));
        self::assertSame([], $pdo->workloadSql);
    }

    public function testFailureFromAHandlerCannotSupplyEngineDiagnosticsThroughItsExceptionClass(): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->errorMode = PDO::ERRMODE_WARNING;
        $primary = new Failure('From a Host handler.', Stage::Update, '23000', 1062);
        $pdo->faults['savepoint'] = $primary;
        $execution = new Execution($pdo);

        self::assertSame($primary, self::thrown(fn() => self::runAttempt($execution, Ownership::JoinHost)));
        self::assertSettlement($execution, Effect::NotRun, Transaction::Unknown, Disposition::DiscardRequired, Stage::Savepoint);
        self::assertSame(['savepoint'], self::controls($pdo));
        self::assertSame([], $pdo->workloadSql);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function unprovenThrownDiagnostics(): iterable
    {
        yield 'warning handler with matching handle metadata' => [PDO::ERRMODE_WARNING, true];
        yield 'exception mode with missing handle metadata' => [PDO::ERRMODE_EXCEPTION, false];
    }

    #[DataProvider('unprovenThrownDiagnostics')]
    public function testThrownPdoExceptionWithoutProvenDriverMetadataKeepsIdentityOnly(int $mode, bool $reportDiagnostic): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->errorMode = $mode;
        $pdo->reportDiagnosticOnThrow = $reportDiagnostic;
        $primary = new PDOException('Handler-created PDOException');
        $primary->errorInfo = ['23000', 1062, 'Not produced by the failed handle'];
        $pdo->faults['savepoint'] = $primary;
        $execution = new Execution($pdo);

        self::assertSame($primary, self::thrown(fn() => self::runAttempt($execution, Ownership::JoinHost)));
        self::assertSettlement($execution, Effect::NotRun, Transaction::Unknown, Disposition::DiscardRequired, Stage::Savepoint);
        self::assertSame(['savepoint'], self::controls($pdo));
    }

    public function testUnacknowledgedHostReleasePreservesFirstFailureEvenIfRecoverySettles(): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->errorMode = PDO::ERRMODE_EXCEPTION;
        $primary = new PDOException('release reported a failure');
        $primary->errorInfo = ['HY000', 1105, 'local control diagnostic'];
        $pdo->faults['release:1'] = $primary;
        $execution = new Execution($pdo);

        self::assertSame($primary, self::thrown(fn() => self::runAttempt($execution, Ownership::JoinHost)));
        self::assertSettlement($execution, Effect::LocalUndone, Transaction::HostActive, Disposition::HostActiveConfirmed, Stage::Release, 'HY000', 1105);
        self::assertSame(['savepoint', 'release', 'rollback-to', 'release'], self::controls($pdo));
        self::assertSame($pdo->controlSql[1], $pdo->controlSql[3]);
        self::assertTrue($pdo->inTransaction());
    }

    public function testLostHostAfterReadCannotWriteOrCleanUpAnotherTransaction(): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->hostLossAt = ['close:read:1'];
        $execution = new Execution($pdo);

        self::assertInstanceOf(Failure::class, self::thrown(fn() => self::runAttempt($execution, Ownership::JoinHost)));
        self::assertSettlement($execution, Effect::NoWrite, Transaction::HostLost, Disposition::DiscardRequired, Stage::Probe);
        self::assertSame(['savepoint'], self::controls($pdo));
        self::assertCount(1, $pdo->workloadSql);
    }

    public function testUnconfirmedCursorCloseStopsWorkWithoutSendingCleanupSql(): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->faults['close:read'] = false;
        $execution = new Execution($pdo);

        self::assertInstanceOf(Failure::class, self::thrown(fn() => self::runAttempt($execution, Ownership::JoinHost)));
        self::assertSettlement($execution, Effect::NoWrite, Transaction::Unknown, Disposition::DiscardRequired, Stage::Read, '23000', 1062);
        self::assertSame('close:read', $pdo->calls[count($pdo->calls) - 1]);
        self::assertSame(['savepoint'], self::controls($pdo));
        self::assertCount(1, $pdo->workloadSql);
    }

    /** @return iterable<string, array{list<list<int|string>>}> */
    public static function invalidTargets(): iterable
    {
        yield 'wrong numeric identity' => [[[8]]];
        yield 'noncanonical numeric shape' => [[['007']]];
        yield 'unrepresentable integer' => [[['18446744073709551615']]];
        yield 'two rows' => [[[7], [7]]];
    }

    /** @param list<list<int|string>> $rows */
    #[DataProvider('invalidTargets')]
    public function testAnInvalidOrOverflowReadNeverDispatchesUpdate(array $rows): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = $rows;
        $execution = new Execution($pdo);

        self::assertInstanceOf(Failure::class, self::thrown(fn() => self::runAttempt($execution, Ownership::Owned)));
        self::assertSettlement($execution, Effect::NoWrite, Transaction::RolledBack, Disposition::IdleConfirmed, Stage::Read);
        self::assertSame(['begin', 'rollback'], self::controls($pdo));
        self::assertCount(1, $pdo->workloadSql);
    }

    public function testUnexpectedAffectedRowsCannotEscapeAnOwnedCommit(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->affected = 2;
        $execution = new Execution($pdo);

        self::assertInstanceOf(Failure::class, self::thrown(fn() => self::runAttempt($execution, Ownership::Owned)));
        self::assertSettlement($execution, Effect::RolledBack, Transaction::RolledBack, Disposition::IdleConfirmed, Stage::Update);
        self::assertSame(['begin', 'rollback'], self::controls($pdo));
        self::assertCount(2, $pdo->workloadSql);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function lockFailures(): iterable
    {
        yield 'MariaDB snapshot invalidates the transaction' => [1020, true];
        yield 'deadlock invalidates the transaction' => [1213, true];
        yield 'timeout with rollback_on_timeout' => [1205, true];
        yield 'timeout keeping the host transaction' => [1205, false];
    }

    #[DataProvider('lockFailures')]
    public function testLockErrorUsesRefreshedTransactionStateRatherThanAssumingEveryTimeoutEndsIt(
        int $code,
        bool $hostLost,
    ): void {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->errorMode = PDO::ERRMODE_EXCEPTION;
        $primary = new PDOException('update driver failure');
        $sqlState = $code === 1213 ? '40001' : 'HY000';
        $primary->errorInfo = [$sqlState, $code, 'driver diagnostic'];
        $pdo->faults['execute:update'] = $primary;
        if ($hostLost) {
            $pdo->hostLossAt = ['execute:update:1'];
        }
        if ($code === 1020) {
            $pdo->version = '11.8.9-MariaDB';
        }
        $execution = new Execution($pdo);

        self::assertSame($primary, self::thrown(fn() => self::runAttempt($execution, Ownership::JoinHost)));
        self::assertSettlement(
            $execution,
            $hostLost ? Effect::Unknown : Effect::LocalUndone,
            $hostLost ? Transaction::HostLost : Transaction::HostActive,
            $hostLost ? Disposition::DiscardRequired : Disposition::HostActiveConfirmed,
            Stage::Update,
            $sqlState,
            $code,
        );
        self::assertSame($hostLost ? ['savepoint'] : ['savepoint', 'rollback-to', 'release'], self::controls($pdo));
    }

    public function testAutocommitOffWithoutActiveHostTransactionNeverFallsBackToOwned(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->autocommit = 0;
        $execution = new Execution($pdo);

        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::thrown(fn() => self::runAttempt($execution, Ownership::JoinHost)));
        self::assertSettlement($execution, Effect::NotRun, Transaction::NotObserved, Disposition::NoAccess, Stage::Admission);
        self::assertSame([], $pdo->workloadSql);
        self::assertSame([], self::controls($pdo));
    }

    /** @return iterable<string, array{int, int, string, int, int, string, bool, int}> */
    public static function ineligibleSessions(): iterable
    {
        yield 'owned disallows explicit active transaction' => [14, 1, 'STRICT_TRANS_TABLES', 1, 1, 'READ-COMMITTED', true, 0];
        yield 'owned disallows autocommit off' => [14, 0, 'STRICT_TRANS_TABLES', 1, 1, 'READ-COMMITTED', false, 0];
        yield 'strict SQL mode is required' => [14, 1, 'NO_ENGINE_SUBSTITUTION', 1, 1, 'READ-COMMITTED', false, 0];
        yield 'foreign keys are required' => [14, 1, 'STRICT_ALL_TABLES', 0, 1, 'READ-COMMITTED', false, 0];
        yield 'unique checks are required' => [14, 1, 'STRICT_ALL_TABLES', 1, 0, 'READ-COMMITTED', false, 0];
        yield 'unsupported isolation' => [14, 1, 'STRICT_ALL_TABLES', 1, 1, 'SERIALIZABLE', false, 0];
        yield 'read-only session' => [14, 1, 'STRICT_ALL_TABLES', 1, 1, 'READ-COMMITTED', false, 1];
    }

    #[DataProvider('ineligibleSessions')]
    public function testKnownIneligibleSessionHasNoAccessWithoutBeginningOrWriting(
        int $session,
        int $autocommit,
        string $sqlMode,
        int $foreignKeyChecks,
        int $uniqueChecks,
        string $isolation,
        bool $active,
        int $readOnly,
    ): void {
        $pdo = new MatchedMutationScriptedPdo(active: $active);
        $pdo->sessionValues['probe:1'] = [$session, $autocommit, '8.4.13', $sqlMode, $foreignKeyChecks, $uniqueChecks];
        $pdo->isolation = $isolation;
        $pdo->readOnly = $readOnly;
        $execution = new Execution($pdo);

        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::thrown(fn() => self::runAttempt($execution, Ownership::Owned)));
        self::assertSettlement($execution, Effect::NotRun, Transaction::NotObserved, Disposition::NoAccess, Stage::Admission);
        self::assertSame([], $pdo->workloadSql);
        self::assertSame([], self::controls($pdo));
    }

    public function testStaleHostActivityIsReplacedByServerRefreshedStateBeforeAnySavepoint(): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->hostLossAt = ['query:probe:1'];
        $execution = new Execution($pdo);

        self::assertInstanceOf(Failure::class, self::thrown(fn() => self::runAttempt($execution, Ownership::JoinHost)));
        self::assertSettlement($execution, Effect::NotRun, Transaction::HostLost, Disposition::DiscardRequired, Stage::Probe);
        self::assertSame([], $pdo->workloadSql);
        self::assertSame([], self::controls($pdo));
    }

    public function testTransportLossStillFencesWhenAWarningHandlerThrowsItsOwnThrowable(): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->errorMode = PDO::ERRMODE_WARNING;
        $handlerError = new RuntimeException('warning-handler error');
        $pdo->faults['execute:update'] = $handlerError;
        $pdo->handleDiagnostics['execute:update:1'] = ['08S01', 2013, 'disconnected transport'];
        $execution = new Execution($pdo);

        self::assertSame($handlerError, self::thrown(fn() => self::runAttempt($execution, Ownership::JoinHost)));
        self::assertSettlement($execution, Effect::Unknown, Transaction::Unknown, Disposition::DiscardRequired, Stage::Update);
        self::assertSame(['savepoint'], self::controls($pdo));
        self::assertSame('execute:update', $pdo->calls[count($pdo->calls) - 1]);
    }

    private static function runAttempt(Execution $execution, Ownership $ownership): bool
    {
        return $execution->run(
            new Plan('fixture', 'ledger', 'scope_id', ['title', 'note', 'enabled', 'weight']),
            7,
            ['title' => 'target', 'note' => null, 'enabled' => true, 'weight' => 19],
            $ownership,
        );
    }

    /** @return list<string> */
    private static function controls(MatchedMutationScriptedPdo $pdo): array
    {
        return $pdo->controls;
    }

    private static function assertSettlement(
        Execution $execution,
        Effect $effect,
        Transaction $transaction,
        Disposition $disposition,
        ?Stage $stage = null,
        ?string $sqlState = null,
        ?int $driverCode = null,
    ): void {
        $settlement = $execution->settlement();
        self::assertInstanceOf(Settlement::class, $settlement);
        self::assertSame($effect, $settlement->operationOutcome);
        self::assertSame($transaction, $settlement->transactionOutcome);
        self::assertSame($disposition, $settlement->disposition);
        self::assertSame($stage, $settlement->failureStage);
        self::assertSame($sqlState, $settlement->sqlState);
        self::assertSame($driverCode, $settlement->driverCode);
    }

    private static function thrown(callable $run): Throwable
    {
        try {
            $run();
        } catch (Throwable $failure) {
            return $failure;
        }
        self::fail('The attempted operation unexpectedly produced a normal result.');
    }
}
