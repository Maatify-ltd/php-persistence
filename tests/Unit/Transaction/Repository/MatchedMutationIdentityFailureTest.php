<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO as Settlement;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException as Failure;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationExecution as Execution;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationTarget as Target;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * The failure evidence of the shared window, reached through the identity path in both its automatic and explicit
 * modes. The scenarios and their expected receipts are the published path's own providers, so one mechanism has one
 * set of expectations: first throwable and numeric diagnostics, only this operation undone, no cleanup after a
 * retirement and no further SQL.
 */
final class MatchedMutationIdentityFailureTest extends TestCase
{
    private const ROW = [42, 'ABC-001', "\0\xff\x01"];

    /**
     * Each published scenario, once with its explicit ownership and once with the same state chosen automatically.
     *
     * @param iterable<string, array<int, mixed>> $cases Published cases whose first element is the explicit ownership.
     *
     * @return iterable<string, array<int, mixed>>
     */
    private static function inBothModes(iterable $cases): iterable
    {
        foreach ($cases as $name => $case) {
            yield "$name, explicit" => $case;
            $case[0] = null;

            yield "$name, automatic" => $case;
        }
    }

    /** @return iterable<string, array<int, mixed>> */
    public static function normalSettlements(): iterable
    {
        foreach (MatchedMutationExecutionTest::normalSettlements() as $name => $case) {
            [$ownership, , $match, , $effect, $transaction, $disposition, $controls] = $case;
            yield "$name, explicit" => [$ownership, $match, $effect, $transaction, $disposition, $controls];
            yield "$name, automatic" => [null, $match, $effect, $transaction, $disposition, $controls];
        }
    }

    /** @param list<string> $controls */
    #[DataProvider('normalSettlements')]
    public function testNormalResultSettlesTheSameBoundaryAndReleasesTheCursorBeforeTheUpdate(
        ?Ownership $ownership,
        bool $match,
        Effect $effect,
        Transaction $transaction,
        Disposition $disposition,
        array $controls,
    ): void {
        $joined = $controls[0] === 'savepoint';
        $pdo = new MatchedMutationScriptedPdo(active: $joined);
        $pdo->rows = $match ? [self::ROW] : [];
        $execution = new Execution($pdo);

        self::assertSame($match, self::attempt($execution, $ownership));
        self::assertSettlement($execution, $effect, $transaction, $disposition);
        self::assertSame($controls, $pdo->controls);
        self::assertSame($joined, $pdo->inTransaction());
        self::assertCount($match ? 2 : 1, $pdo->workloadSql);
        self::assertCount($match ? 2 : 1, array_filter($pdo->calls, static fn(string $call): bool => $call === 'fetch:read'), 'A matched read fetches the row and then EOF.');
        if ($match) {
            $readClosed = array_search('close:read', $pdo->calls, true);
            $writeStarted = array_search('prepare:update', $pdo->calls, true);
            self::assertIsInt($readClosed);
            self::assertIsInt($writeStarted);
            self::assertLessThan($writeStarted, $readClosed, 'The read cursor is released before the UPDATE is sent.');
        }
    }

    /** @return iterable<string, array<int, mixed>> */
    public static function unacknowledgedControls(): iterable
    {
        foreach (self::inBothModes(MatchedMutationExecutionTest::unacknowledgedControls()) as $name => $case) {
            yield $name => $case;
        }
    }

    /** @param list<string> $controls */
    #[DataProvider('unacknowledgedControls')]
    public function testUnacknowledgedControlKeepsOriginalNumericDiagnosticBeforeAnyCleanup(
        ?Ownership $ownership,
        bool $match,
        string $fault,
        Stage $stage,
        Effect $effect,
        Transaction $transaction,
        array $controls,
    ): void {
        $joined = $controls[0] === 'savepoint';
        $pdo = new MatchedMutationScriptedPdo(active: $joined);
        $pdo->rows = $match ? [self::ROW] : [];
        $pdo->faults[$fault] = false;
        $execution = new Execution($pdo);

        $failure = self::thrown(fn() => self::attempt($execution, $ownership));

        self::assertInstanceOf(Failure::class, $failure);
        self::assertSame($stage, $failure->failureStage);
        self::assertSame('HY000', $failure->sqlState);
        self::assertSame(2013, $failure->driverCode);
        self::assertStringNotContainsString('pdo diagnostic must not leak', $failure->getMessage());
        self::assertSettlement($execution, $effect, $transaction, Disposition::DiscardRequired, $stage, 'HY000', 2013);
        self::assertSame($controls, $pdo->controls, 'No cleanup control follows an unacknowledged control.');
        if ($stage === Stage::Begin || $stage === Stage::Savepoint) {
            self::assertSame([], $pdo->workloadSql);
        }
    }

    /** @return iterable<string, array<int, mixed>> */
    public static function acknowledgedEndControls(): iterable
    {
        foreach (MatchedMutationExecutionTest::acknowledgedEndControls() as $name => [$match, $end, $effect, $transaction]) {
            yield "$name, explicit" => [Ownership::Owned, $match, $end, $effect, $transaction];
            yield "$name, automatic" => [null, $match, $end, $effect, $transaction];
        }
    }

    #[DataProvider('acknowledgedEndControls')]
    public function testAcknowledgedOwnedEndSurvivesAPostControlFailure(?Ownership $ownership, bool $match, string $end, Effect $effect, Transaction $transaction): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = $match ? [self::ROW] : [];
        $pdo->faults["query:probe after $end"] = false;
        $execution = new Execution($pdo);

        self::assertInstanceOf(Failure::class, self::thrown(fn() => self::attempt($execution, $ownership)));
        self::assertSettlement($execution, $effect, $transaction, Disposition::DiscardRequired, Stage::Confirmation, 'HY000', 2013);
        self::assertSame(['begin', $end], $pdo->controls);
    }

    /** @return iterable<string, array<int, mixed>> */
    public static function acknowledgedWindowControls(): iterable
    {
        foreach (self::inBothModes(MatchedMutationExecutionTest::acknowledgedWindowControls()) as $name => $case) {
            yield $name => $case;
        }
    }

    /** @param list<string> $controls */
    #[DataProvider('acknowledgedWindowControls')]
    public function testNoAdditionalControlOrWorkIsSentWhenAnAcknowledgedWindowCannotBeConfirmed(
        ?Ownership $ownership,
        bool $match,
        string $control,
        Effect $effect,
        array $controls,
        int $workloadStatements,
    ): void {
        $pdo = new MatchedMutationScriptedPdo(active: $controls[0] === 'savepoint');
        $pdo->rows = $match ? [self::ROW] : [];
        $pdo->faults["query:probe after $control"] = false;
        $execution = new Execution($pdo);

        self::assertInstanceOf(Failure::class, self::thrown(fn() => self::attempt($execution, $ownership)));
        self::assertSettlement($execution, $effect, Transaction::Unknown, Disposition::DiscardRequired, Stage::Confirmation, 'HY000', 2013);
        self::assertSame($controls, $pdo->controls);
        self::assertCount($workloadStatements, $pdo->workloadSql);
    }

    /** @return iterable<string, array{Ownership|null, string, Stage, string, int}> */
    public static function recoverableDriverFailures(): iterable
    {
        foreach (MatchedMutationExecutionTest::recoverableDriverFailures() as $name => [$fault, $stage, $sqlState, $code]) {
            yield "$name, explicit" => [Ownership::JoinHost, $fault, $stage, $sqlState, $code];
            yield "$name, automatic" => [null, $fault, $stage, $sqlState, $code];
        }
    }

    #[DataProvider('recoverableDriverFailures')]
    public function testDriverDiagnosticIsCapturedAtThePointOfFailureAndOnlyThisOperationIsUndone(
        ?Ownership $ownership,
        string $fault,
        Stage $stage,
        string $sqlState,
        int $driverCode,
    ): void {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->rows = [self::ROW];
        $pdo->faults[$fault] = false;
        $pdo->diagnostic = ['42000', 1064, 'pdo diagnostic must not leak'];
        $execution = new Execution($pdo);

        $failure = self::thrown(fn() => self::attempt($execution, $ownership));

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
        self::assertSame(['savepoint', 'rollback-to', 'release'], $pdo->controls);
        self::assertSame($stage === Stage::Read ? 1 : 2, count($pdo->workloadSql));
    }

    /** @return iterable<string, array{Ownership|null}> */
    public static function bothModes(): iterable
    {
        yield 'explicit JoinHost' => [Ownership::JoinHost];
        yield 'automatic' => [null];
    }

    #[DataProvider('bothModes')]
    public function testAcknowledgedUndoRemainsKnownWhenReleaseFailsAfterThePrimaryWriteFailure(?Ownership $ownership): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->rows = [self::ROW];
        $pdo->errorMode = PDO::ERRMODE_EXCEPTION;
        $primary = new PDOException('write failed');
        $primary->errorInfo = ['23000', 1452, 'foreign-key fixture'];
        $pdo->faults['execute:update'] = $primary;
        $pdo->faults['release'] = new RuntimeException('cleanup failed');
        $execution = new Execution($pdo);

        self::assertSame($primary, self::thrown(fn() => self::attempt($execution, $ownership)));
        self::assertSettlement($execution, Effect::LocalUndone, Transaction::Unknown, Disposition::DiscardRequired, Stage::Update, '23000', 1452);
        self::assertSame(['savepoint', 'rollback-to', 'release'], $pdo->controls);
    }

    #[DataProvider('bothModes')]
    public function testUnacknowledgedUpdateInOwnedIsRolledBackOnceAndKeepsTheFirstThrowable(?Ownership $ownership): void
    {
        $owned = $ownership === null ? null : Ownership::Owned;
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [self::ROW];
        $pdo->errorMode = PDO::ERRMODE_EXCEPTION;
        $primary = new PDOException('write failed');
        $primary->errorInfo = ['23000', 1062, 'duplicate fixture'];
        $pdo->faults['execute:update'] = $primary;
        $execution = new Execution($pdo);

        self::assertSame($primary, self::thrown(fn() => self::attempt($execution, $owned)));
        self::assertSettlement($execution, Effect::RolledBack, Transaction::RolledBack, Disposition::IdleConfirmed, Stage::Update, '23000', 1062);
        self::assertSame(['begin', 'rollback'], $pdo->controls);
        self::assertSame(
            ['START TRANSACTION READ WRITE', 'ROLLBACK AND NO CHAIN NO RELEASE'],
            $pdo->controlSql,
            'The undo carries NO CHAIN NO RELEASE whatever the session completion_type.',
        );
        self::assertCount(2, $pdo->workloadSql, 'The failed UPDATE is never retried.');
    }

    #[DataProvider('bothModes')]
    public function testLostHostAfterReadCannotWriteOrCleanUpAnotherTransaction(?Ownership $ownership): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->rows = [self::ROW];
        $pdo->hostLossAt = ['close:read:1'];
        $execution = new Execution($pdo);

        self::assertInstanceOf(Failure::class, self::thrown(fn() => self::attempt($execution, $ownership)));
        self::assertSettlement($execution, Effect::NoWrite, Transaction::HostLost, Disposition::DiscardRequired, Stage::Probe);
        self::assertSame(['savepoint'], $pdo->controls);
        self::assertCount(1, $pdo->workloadSql);
    }

    #[DataProvider('bothModes')]
    public function testUnconfirmedCursorCloseStopsWorkWithoutSendingCleanupSql(?Ownership $ownership): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->rows = [self::ROW];
        $pdo->faults['close:read'] = false;
        $execution = new Execution($pdo);

        self::assertInstanceOf(Failure::class, self::thrown(fn() => self::attempt($execution, $ownership)));
        self::assertSettlement($execution, Effect::NoWrite, Transaction::Unknown, Disposition::DiscardRequired, Stage::Read, '23000', 1062);
        self::assertSame('close:read', $pdo->calls[count($pdo->calls) - 1]);
        self::assertSame(['savepoint'], $pdo->controls);
        self::assertCount(1, $pdo->workloadSql);
    }

    /** @return iterable<string, array{Ownership|null, int, bool}> */
    public static function lockFailures(): iterable
    {
        foreach (MatchedMutationExecutionTest::lockFailures() as $name => [$code, $lost]) {
            yield "$name, explicit" => [Ownership::JoinHost, $code, $lost];
            yield "$name, automatic" => [null, $code, $lost];
        }
    }

    #[DataProvider('lockFailures')]
    public function testLockErrorUsesRefreshedTransactionStateRatherThanAssumingEveryTimeoutEndsIt(?Ownership $ownership, int $code, bool $hostLost): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->rows = [self::ROW];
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

        self::assertSame($primary, self::thrown(fn() => self::attempt($execution, $ownership)));
        self::assertSettlement(
            $execution,
            $hostLost ? Effect::Unknown : Effect::LocalUndone,
            $hostLost ? Transaction::HostLost : Transaction::HostActive,
            $hostLost ? Disposition::DiscardRequired : Disposition::HostActiveConfirmed,
            Stage::Update,
            $sqlState,
            $code,
        );
        self::assertSame($hostLost ? ['savepoint'] : ['savepoint', 'rollback-to', 'release'], $pdo->controls);
    }

    #[DataProvider('bothModes')]
    public function testTransportLossStillFencesWhenAWarningHandlerThrowsItsOwnThrowable(?Ownership $ownership): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->rows = [self::ROW];
        $pdo->errorMode = PDO::ERRMODE_WARNING;
        $handlerError = new RuntimeException('warning-handler error');
        $pdo->faults['execute:update'] = $handlerError;
        $pdo->handleDiagnostics['execute:update:1'] = ['08S01', 2013, 'disconnected transport'];
        $execution = new Execution($pdo);

        self::assertSame($handlerError, self::thrown(fn() => self::attempt($execution, $ownership)));
        self::assertSettlement($execution, Effect::Unknown, Transaction::Unknown, Disposition::DiscardRequired, Stage::Update);
        self::assertSame(['savepoint'], $pdo->controls);
        self::assertSame('execute:update', $pdo->calls[count($pdo->calls) - 1]);
    }

    #[DataProvider('bothModes')]
    public function testUnexpectedAffectedRowsCannotEscapeAnOwnedCommit(?Ownership $ownership): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [self::ROW];
        $pdo->affected = 2;
        $execution = new Execution($pdo);

        self::assertInstanceOf(Failure::class, self::thrown(fn() => self::attempt($execution, $ownership === null ? null : Ownership::Owned)));
        self::assertSettlement($execution, Effect::RolledBack, Transaction::RolledBack, Disposition::IdleConfirmed, Stage::Update);
        self::assertSame(['begin', 'rollback'], $pdo->controls);
        self::assertCount(2, $pdo->workloadSql);
    }

    private static function attempt(Execution $execution, ?Ownership $ownership): bool
    {
        $plan = new Plan('fixture', 'rules', [
            'tenant_id' => Domain::integer(0, '18446744073709551615'),
            'code' => Domain::text(),
            'token' => Domain::binary(),
        ], ['effect']);

        return $execution->runTarget(
            Target::identity($plan, $plan->normalizeIdentity(['tenant_id' => 42, 'code' => 'ABC-001', 'token' => "\0\xff\x01"])),
            ['effect' => 'deny'],
            $ownership,
        );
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
