<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptCleanupStatusEnum as Cleanup;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptConnectionObservationEnum as Observation;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum as HostAction;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum as Outcome;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationRootSeam;
use Maatify\PhpPersistence\Transaction\Repository\TransactionAttemptConnection;
use Maatify\PhpPersistence\Transaction\Repository\TransactionAttemptExecution;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Root dispatch, end and session-proof evidence (#132 F142-08 group 1) on the actual shared engine, driven through
 * its internal root seam with the scripted driver. SIMULATED evidence: it proves the engine's decisions, receipts and
 * exact call ledger for scripted driver outcomes, not native server timing. Native roots, rollback, KILL loss and the
 * known refusals stay with the integration tests.
 */
final class TransactionRootDispatchAndEndProofTest extends TestCase
{
    private static function pdo(): MatchedMutationScriptedPdo
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->errorMode = PDO::ERRMODE_EXCEPTION;

        return $pdo;
    }

    /**
     * @param callable(): mixed $work
     * @param (\Closure(): void)|null $onAdmit Runs inside admission, before START is considered.
     * @param (\Closure(): bool)|null $extraGate Memory-only gate condition ANDed with the always-open base gate.
     *
     * @return array{?Throwable, TransactionAttemptSettlementDTO}
     */
    private static function root(MatchedMutationScriptedPdo $pdo, callable $work, ?\Closure $onAdmit = null, ?\Closure $extraGate = null): array
    {
        $gate = static fn(): bool => $extraGate === null || $extraGate();
        $seam = new MatchedMutationRootSeam(
            static function () use ($onAdmit): string {
                if ($onAdmit !== null) {
                    $onAdmit();
                }

                return '14';
            },
            static fn(): bool => true,
            static function (): void {},
            $gate,
            static fn(): ?Throwable => null,
            static fn(bool $clean): bool => true,
            static function (?Throwable $failure): void {},
        );
        $execution = new TransactionAttemptExecution();
        $execution->claim();
        $thrown = null;
        try {
            $execution->root(new TransactionAttemptConnection($pdo, $gate), $work, $seam);
        } catch (Throwable $caught) {
            $thrown = $caught;
        }
        $receipt = $execution->settlement();
        self::assertNotNull($receipt);

        return [$thrown, $receipt];
    }

    public function testASuccessfulRootHasExactlyTheExpectedInteractionLedger(): void
    {
        $pdo = self::pdo();
        [$thrown, $receipt] = self::root($pdo, static fn(): string => 'payload');

        self::assertNull($thrown);
        $ledger = [
            'begin',
            'query:id',
            'fetch:id',
            'fetch:id',
            'close:id',
            'savepoint',
            'query:id',
            'fetch:id',
            'fetch:id',
            'close:id',
            'release',
            'commit',
            'query:id',
            'fetch:id',
            'fetch:id',
            'close:id',
        ];
        self::assertSame($ledger, $pdo->calls);
        self::assertSame(['begin', 'savepoint', 'release', 'commit'], $pdo->controls);
        self::assertSame(Outcome::Committed, $receipt->transactionOutcome);
        self::assertSame(Observation::IdleObserved, $receipt->connectionObservation);
        self::assertSame(HostAction::None, $receipt->hostAction);
    }

    public function testAStartRefusedBeforeDispatchIsNotStartedAndDispatchesNothing(): void
    {
        $pdo = self::pdo();
        $state = new \stdClass();
        $state->closed = false;
        [$thrown, $receipt] = self::root(
            $pdo,
            static fn(): string => 'never',
            static function () use ($state): void {
                $state->closed = true; // The authority is gone before START reaches the driver.
            },
            static fn(): bool => $state->closed !== true,
        );

        self::assertNotNull($thrown);
        self::assertSame([], $pdo->controls, 'The refused START never reached the driver.');
        self::assertSame([], $pdo->calls);
        self::assertSame(Outcome::NotStarted, $receipt->transactionOutcome, 'A gate refusal is never recorded as a sent START.');
    }

    /** @return iterable<string, array{Throwable|false}> */
    public static function lostStartReplies(): iterable
    {
        yield 'driver throws after dispatch' => [new PDOException('lost reply')];
        yield 'driver reports failure' => [false];
    }

    #[DataProvider('lostStartReplies')]
    public function testAStartDispatchedButNotAcknowledgedIsUnknownAndNeverEndedBlindly(Throwable|false $fault): void
    {
        $pdo = self::pdo();
        $pdo->faults['begin'] = $fault;
        [$thrown, $receipt] = self::root($pdo, static fn(): string => 'never');

        self::assertNotNull($thrown);
        if ($fault instanceof Throwable) {
            self::assertSame($fault, $thrown, 'The exact driver Throwable escapes.');
        }
        self::assertSame(['begin'], $pdo->controls, 'No rollback, commit or savepoint follows an unacknowledged START.');
        self::assertSame(Outcome::Unknown, $receipt->transactionOutcome, 'START was dispatched; its effect is unknown.');
        self::assertSame(Stage::Begin, $receipt->failureStage);
        self::assertSame(Observation::Unconfirmed, $receipt->connectionObservation);
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
        self::assertNotContains('hint', $pdo->trace, 'No inTransaction read follows the failed START.');
    }

    /** @return iterable<string, array{Throwable|false}> */
    public static function unacknowledgedEnds(): iterable
    {
        yield 'COMMIT throws' => [new PDOException('commit reply lost')];
        yield 'COMMIT reports failure' => [false];
    }

    #[DataProvider('unacknowledgedEnds')]
    public function testAnUnacknowledgedCommitStaysUnknownAndIsNeverFollowedByARollbackOrAProbe(Throwable|false $fault): void
    {
        $pdo = self::pdo();
        $pdo->faults['commit'] = $fault;
        [$thrown, $receipt] = self::root($pdo, static fn(): string => 'payload');

        self::assertNotNull($thrown);
        if ($fault instanceof Throwable) {
            self::assertSame($fault, $thrown);
        }
        self::assertSame(['begin', 'savepoint', 'release', 'commit'], $pdo->controls, 'No rollback or second end follows.');
        self::assertSame(Outcome::Unknown, $receipt->transactionOutcome, 'No acknowledged end: never Committed.');
        self::assertSame(Stage::Commit, $receipt->failureStage);
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
        self::assertCount(2, array_keys($pdo->calls, 'query:id', true), 'No idle confirmation was attempted after the failed end.');
    }

    public function testAnAcknowledgedCommitFollowedByAFailedIdleConfirmationStaysCommittedButUnconfirmed(): void
    {
        $fault = new PDOException('probe after commit lost');
        $pdo = self::pdo();
        $pdo->faults['query:id:3'] = $fault;
        [$thrown, $receipt] = self::root($pdo, static fn(): string => 'payload');

        self::assertSame($fault, $thrown);
        self::assertSame(['begin', 'savepoint', 'release', 'commit'], $pdo->controls);
        self::assertSame(Outcome::Committed, $receipt->transactionOutcome, 'An acknowledged end is monotonic.');
        self::assertSame(Stage::ConfirmAfterEnd, $receipt->failureStage);
        self::assertSame(Observation::Unconfirmed, $receipt->connectionObservation);
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
    }

    public function testAnAcknowledgedRollbackFollowedByAFailedIdleConfirmationKeepsTheFirstThrowable(): void
    {
        $first = new RuntimeException('callback failed');
        $secondary = new PDOException('probe after rollback lost');
        $pdo = self::pdo();
        $pdo->faults['query:id:3'] = $secondary;
        [$thrown, $receipt] = self::root($pdo, static function () use ($first): never {
            throw $first;
        });

        self::assertSame($first, $thrown, 'The exact callback Throwable keeps precedence over the cleanup failure.');
        self::assertSame(['begin', 'savepoint', 'release', 'rollback'], $pdo->controls);
        self::assertSame(Outcome::RolledBack, $receipt->transactionOutcome, 'An acknowledged ROLLBACK stays acknowledged.');
        self::assertSame(Cleanup::Unconfirmed, $receipt->cleanupStatus);
        self::assertSame(Stage::ConfirmAfterEnd, $receipt->cleanupFailureStage);
        self::assertSame(Observation::Unconfirmed, $receipt->connectionObservation);
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
    }

    /** @return iterable<string, array{callable(MatchedMutationScriptedPdo): void}> */
    public static function badSessionProofs(): iterable
    {
        yield 'no row' => [
            static function (MatchedMutationScriptedPdo $pdo): void {
                $pdo->queryRows['id'] = [];
            },
        ];
        yield 'an extra row' => [
            static function (MatchedMutationScriptedPdo $pdo): void {
                $pdo->queryRows['id'] = [[14], [14]];
            },
        ];
        yield 'another session id' => [
            static function (MatchedMutationScriptedPdo $pdo): void {
                $pdo->queryRows['id'] = [[15]];
            },
        ];
        yield 'a non-canonical id' => [
            static function (MatchedMutationScriptedPdo $pdo): void {
                $pdo->queryRows['id'] = [['014']];
            },
        ];
        yield 'a zero id' => [
            static function (MatchedMutationScriptedPdo $pdo): void {
                $pdo->queryRows['id'] = [[0]];
            },
        ];
        yield 'the query returns false' => [
            static function (MatchedMutationScriptedPdo $pdo): void {
                $pdo->faults['query:id'] = false;
            },
        ];
        yield 'the query throws' => [
            static function (MatchedMutationScriptedPdo $pdo): void {
                $pdo->faults['query:id'] = new PDOException('probe lost');
            },
        ];
        yield 'the status is not an explicit EOF' => [
            static function (MatchedMutationScriptedPdo $pdo): void {
                $pdo->errorCodeValues['id'] = '02000';
            },
        ];
        yield 'the status read is missing' => [
            static function (MatchedMutationScriptedPdo $pdo): void {
                $pdo->errorCodeValues['id'] = null;
            },
        ];
        yield 'the cursor release fails' => [
            static function (MatchedMutationScriptedPdo $pdo): void {
                $pdo->faults['close:id'] = false;
            },
        ];
        yield 'the cursor release throws' => [
            static function (MatchedMutationScriptedPdo $pdo): void {
                $pdo->faults['close:id'] = new PDOException('release lost');
            },
        ];
    }

    /** @param callable(MatchedMutationScriptedPdo): void $break */
    #[DataProvider('badSessionProofs')]
    public function testAnUnprovenSessionAfterStartSendsNoEndNoSavepointAndNoInTransactionRead(callable $break): void
    {
        $pdo = self::pdo();
        $break($pdo);
        $calls = 0;
        [$thrown, $receipt] = self::root($pdo, static function () use (&$calls): string {
            ++$calls;

            return 'never';
        });

        self::assertNotNull($thrown);
        self::assertSame(0, $calls, 'The work never ran on an unproven session.');
        self::assertSame(['begin'], $pdo->controls, 'No savepoint, rollback or commit follows an unproven session.');
        self::assertNotContains('hint', $pdo->trace, 'No inTransaction read follows a failed session proof.');
        self::assertSame(Outcome::Unknown, $receipt->transactionOutcome);
        self::assertSame(Stage::ConfirmStart, $receipt->failureStage);
        self::assertSame(Observation::Unconfirmed, $receipt->connectionObservation);
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
    }

    public function testAnExternalThrowableFromTheProofKeepsItsExactIdentity(): void
    {
        $fault = new PDOException('probe lost');
        $pdo = self::pdo();
        $pdo->faults['query:id'] = $fault;
        [$thrown] = self::root($pdo, static fn(): string => 'never');

        self::assertSame($fault, $thrown);
    }

    public function testAProofBeforeTheEndThatReportsAnotherSessionSendsNeitherACommitNorABlindRollback(): void
    {
        $pdo = self::pdo();
        $pdo->queryRows['id'] = [[14]];
        $pdo->onEvent = static function (string $event) use ($pdo): void {
            if ($event === 'query:id:2') {
                $pdo->queryRows['id'] = [[99]];
            }
        };
        [$thrown, $receipt] = self::root($pdo, static fn(): string => 'payload');

        self::assertInstanceOf(TransactionExecutionException::class, $thrown);
        self::assertSame(['begin', 'savepoint'], $pdo->controls, 'No COMMIT and no blind ROLLBACK on an unproven session.');
        self::assertSame(Outcome::Unknown, $receipt->transactionOutcome);
        self::assertSame(Stage::ConfirmBeforeEnd, $receipt->failureStage);
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
    }

    public function testAClosedGateAfterTheCallbackReadsAndSendsNothingMoreOnEveryProbeCounter(): void
    {
        $pdo = self::pdo();
        $shared = new \stdClass();
        $shared->closed = false;
        $shared->snapshot = null;
        $state = static fn(): array => [$pdo->calls, $pdo->trace, $pdo->controlSql, $pdo->diagnosticReads, $pdo->errorCodeLog, $pdo->attributeReads, $pdo->rowCountReads];
        [$thrown, $receipt] = self::root(
            $pdo,
            static function () use ($shared): string {
                $shared->closed = true;

                return 'payload';
            },
            null,
            static function () use ($shared, $state): bool {
                if ($shared->closed === true && $shared->snapshot === null) {
                    $shared->snapshot = $state();
                }

                return $shared->closed !== true;
            },
        );

        self::assertInstanceOf(TransactionExecutionException::class, $thrown);
        self::assertNotNull($shared->snapshot);
        self::assertSame($shared->snapshot, $state(), 'Not one driver call, diagnostic read, errorCode read, attribute read or rowCount read followed the closed gate.');
        self::assertSame(Outcome::Unknown, $receipt->transactionOutcome);
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
    }

    public function testEveryStatusReadOfTheSuccessfulRootIsInTheErrorCodeLedger(): void
    {
        $pdo = self::pdo();
        self::root($pdo, static fn(): string => 'payload');

        self::assertSame(['id', 'id', 'id'], $pdo->errorCodeLog, 'One status read per session proof, none for the controls.');
    }

    public function testAConfiguredStatusFaultIsStillCountedAsAStatusReadAndBypassesErrorInfo(): void
    {
        $fault = new RuntimeException('status read lost');
        $pdo = self::pdo();
        $pdo->errorCodeFaults['id'] = $fault;
        [$thrown] = self::root($pdo, static fn(): string => 'never');

        self::assertSame($fault, $thrown);
        self::assertSame(['id'], $pdo->errorCodeLog);
        self::assertSame(0, $pdo->diagnosticReads, 'A configured errorCode fault bypasses errorInfo; the ledger still records the read.');
    }
}
