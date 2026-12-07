<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use LogicException;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptCleanupStatusEnum as Cleanup;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum as HostAction;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum as Operation;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum as Ownership;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum as Outcome;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationAdmissionRecord;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationFailureRecorder;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationRootSeam;
use Maatify\PhpPersistence\Transaction\Repository\TransactionAttemptConnection;
use Maatify\PhpPersistence\Transaction\Repository\TransactionAttemptExecution;

/**
 * Root step and cleanup diagnostics (#132 S1-U3, F142-01/02) on the shared engine, with a scripted driver
 * (simulated evidence, not a real engine): the first Throwable keeps its identity when diagnostics fail or are
 * fabricated, and no driver call follows a closed gate.
 */
final class TransactionRootDiagnosticPrecedenceTest extends TestCase
{
    /**
     * @param callable(): mixed $work
     *
     * @return array{?Throwable, TransactionAttemptSettlementDTO}
     */
    private static function root(MatchedMutationScriptedPdo $pdo, callable $work, ?\Closure $gate = null, ?\Closure $enter = null): array
    {
        $open = true;
        $gate ??= static function () use (&$open): bool {
            return $open;
        };
        $seam = new MatchedMutationRootSeam(
            static fn(): string => '14',
            $enter ?? static fn(): bool => true,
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

    private static function pdo(): MatchedMutationScriptedPdo
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->errorMode = PDO::ERRMODE_EXCEPTION;

        return $pdo;
    }

    public function testASecondaryDiagnosticFailureOnAStepNeverReplacesTheExternalFirstThrowable(): void
    {
        $hostRaised = new HostRaisedPdoException('original');
        $pdo = self::pdo();
        $pdo->faults['begin'] = $hostRaised;
        $pdo->reportDiagnosticOnThrow = false;
        [$thrown, $receipt] = self::root($pdo, static fn(): null => null);

        self::assertSame($hostRaised, $thrown);
        self::assertSame(Stage::Begin, $receipt->failureStage);
        self::assertNull($receipt->failureSqlState);
        self::assertNull($receipt->failureDriverCode);
    }

    public function testASecondaryDiagnosticFailureDuringRollbackNeverReplacesTheEscapingCallbackThrowable(): void
    {
        $callbackFailure = new LogicException('callback');
        $pdo = self::pdo();
        $pdo->faults['rollback'] = new HostRaisedPdoException('rollback');
        $pdo->reportDiagnosticOnThrow = false;
        [$thrown, $receipt] = self::root($pdo, static function () use ($callbackFailure): never {
            throw $callbackFailure;
        });

        self::assertSame($callbackFailure, $thrown, 'The cleanup is documented as never throwing.');
        self::assertSame(Stage::Callback, $receipt->failureStage);
        self::assertSame(Stage::Rollback, $receipt->cleanupFailureStage);
        self::assertNull($receipt->cleanupSqlState);
        self::assertNull($receipt->cleanupDriverCode);
        self::assertSame('STOP_AND_RECONCILE_CONNECTION', $receipt->hostAction->value);
    }

    public function testHandlerFabricatedDiagnosticsOfTheSameTypeAreNotDriverFacts(): void
    {
        $fabricated = new PDOException('handler');
        $fabricated->errorInfo = ['23000', 1062, 'fabricated by a Host handler'];
        $pdo = self::pdo();
        $pdo->faults['begin'] = $fabricated;
        $pdo->reportDiagnosticOnThrow = false; // The emitting handle reports no failure of its own.
        [$thrown, $receipt] = self::root($pdo, static fn(): null => null);

        self::assertSame($fabricated, $thrown);
        self::assertNull($receipt->failureSqlState);
        self::assertNull($receipt->failureDriverCode);
    }

    public function testFreshSameHandleEvidenceIsKeptForAThrownAndAReturnedFailure(): void
    {
        $thrownFailure = new PDOException('driver');
        $thrownFailure->errorInfo = ['23000', 1062, 'm'];
        $pdo = self::pdo();
        $pdo->faults['begin'] = $thrownFailure; // reportDiagnosticOnThrow: the handle itself reports the same failure.
        [$thrown, $receipt] = self::root($pdo, static fn(): null => null);
        self::assertSame($thrownFailure, $thrown);
        self::assertSame(['23000', 1062], [$receipt->failureSqlState, $receipt->failureDriverCode]);

        $returned = self::pdo();
        $returned->faults['begin'] = false;
        [$thrown, $receipt] = self::root($returned, static fn(): null => null);
        self::assertNotNull($thrown);
        self::assertSame(['HY000', 2013], [$receipt->failureSqlState, $receipt->failureDriverCode]);
    }

    public function testAFailingSecondaryDiagnosticReadYieldsNoFactsAndKeepsTheFirstThrowable(): void
    {
        $first = new PDOException('driver');
        $first->errorInfo = ['23000', 1062, 'm'];
        $pdo = self::pdo();
        $pdo->faults['begin'] = $first;
        $pdo->errorInfoFault = new RuntimeException('diagnostic read failed');
        [$thrown, $receipt] = self::root($pdo, static fn(): null => null);

        self::assertSame($first, $thrown);
        self::assertNull($receipt->failureSqlState);
        self::assertNull($receipt->failureDriverCode);
    }

    public function testALostAuthorityBeforeCaptureReadsNoDiagnosticsAndSendsNothingMore(): void
    {
        $open = true;
        $first = new PDOException('driver');
        $first->errorInfo = ['23000', 1062, 'm'];
        $pdo = self::pdo();
        $pdo->faults['begin'] = $first;
        $pdo->onEvent = static function (string $event) use (&$open): void {
            if ($event === 'begin:1') {
                $open = false; // Authority is lost at the failing call itself.
            }
        };
        [$thrown, $receipt] = self::root($pdo, static fn(): null => null, static function () use (&$open): bool {
            return $open;
        });

        self::assertSame($first, $thrown);
        self::assertSame(0, $pdo->diagnosticReads, 'No diagnostic read after the authority was lost.');
        self::assertSame(['begin'], $pdo->controls, 'No probe, rollback or other control follows.');
        self::assertNull($receipt->failureSqlState);
    }

    public function testAuthorityLostDuringTheDiagnosticReadOfAStepKeepsTheFirstAndSendsNothingMore(): void
    {
        foreach (['returned' => false, 'thrown' => new PDOException('driver')] as $kind => $fault) {
            $open = true;
            $pdo = self::pdo();
            $pdo->faults['begin'] = $fault;
            $pdo->pdoErrorInfo = ['HY000', 2013, 'm'];
            $pdo->onDiagnostic = static function () use (&$open): void {
                $open = false;
            };
            [$thrown, $receipt] = self::root($pdo, static fn(): null => null, static function () use (&$open): bool {
                return $open;
            });

            self::assertNotNull($thrown, $kind);
            if ($kind === 'thrown') {
                self::assertSame($fault, $thrown);
            }
            self::assertNull($receipt->failureSqlState, $kind);
            self::assertNull($receipt->failureDriverCode, $kind);
            self::assertSame(['begin'], $pdo->trace, "$kind: no probe, rollback or hint after the loss.");
        }
    }

    /**
     * @param \Closure(): ?string $admit
     * @param (\Closure(Throwable): array{?string, ?int})|null $facts
     *
     * @return array{?Throwable, TransactionAttemptSettlementDTO, bool}
     */
    private static function admission(MatchedMutationScriptedPdo $pdo, \Closure $admit, ?\Closure $facts): array
    {
        $ran = false;
        $seam = new MatchedMutationRootSeam(
            $admit,
            static fn(): bool => true,
            static function (): void {},
            static fn(): bool => true,
            static fn(): ?Throwable => null,
            static fn(bool $clean): bool => true,
            static function (?Throwable $failure): void {},
            $facts,
        );
        $execution = new TransactionAttemptExecution();
        $execution->claim();
        $thrown = null;
        try {
            $execution->root(new TransactionAttemptConnection($pdo, static fn(): bool => true), static function () use (&$ran): void {
                $ran = true;
            }, $seam);
        } catch (Throwable $caught) {
            $thrown = $caught;
        }
        $receipt = $execution->settlement();
        self::assertNotNull($receipt);

        return [$thrown, $receipt, $ran];
    }

    public function testAnAdmissionFailureTakesItsFactsFromTheAdmissionBoundaryAndNothingElse(): void
    {
        $pdo = self::pdo();
        $pdo->pdoErrorInfo = ['23000', 1062, 'a borrowed holder or Host diagnostic'];
        $record = new MatchedMutationAdmissionRecord();
        $failure = new RuntimeException('probe not acknowledged');
        $record->note($failure, ['08006', 2013]);
        [$thrown, $receipt, $ran] = self::admission($pdo, static function () use ($failure): never {
            throw $failure;
        }, static fn(Throwable $f): array => $record->factsOf($f));

        self::assertSame($failure, $thrown);
        self::assertFalse($ran);
        self::assertSame(['08006', 2013], [$receipt->failureSqlState, $receipt->failureDriverCode]);
        self::assertSame(Stage::Admission, $receipt->failureStage);
        self::assertSame(Outcome::NotStarted, $receipt->transactionOutcome);
        self::assertSame([], $pdo->trace, 'Failed admission reaches no START, probe or diagnostic read of the holder.');
        self::assertSame(0, $pdo->diagnosticReads);

        $other = new RuntimeException('another failure');
        self::assertSame([null, null], $record->factsOf($other), 'Facts belong to the exact recorded failure only.');
    }

    public function testUnprovenAdmissionFactsStayNullAndNoHolderFactIsBorrowed(): void
    {
        $pdo = self::pdo();
        $pdo->pdoErrorInfo = ['23000', 1062, 'must not be borrowed'];
        $failure = new RuntimeException('external');
        [$thrown, $receipt] = self::admission($pdo, static function () use ($failure): never {
            throw $failure;
        }, static fn(Throwable $f): array => [null, null]);

        self::assertSame($failure, $thrown);
        self::assertNull($receipt->failureSqlState);
        self::assertNull($receipt->failureDriverCode);
        self::assertSame(0, $pdo->diagnosticReads);
    }

    public function testTheRecorderDisclosesOriginAndFactsOnlyForTheExactRecordedThrowable(): void
    {
        $recorder = new MatchedMutationFailureRecorder();
        $first = new RuntimeException('first');
        $recorder->record($first, Source::DriverReturnedFailure, Site::SessionProbeQuery, null, 'HY000', 2006);
        $recorder->record(new RuntimeException('later'), Source::LibraryDetected, Site::AuthorityGate, null, '23000', 1062);

        self::assertSame(Source::DriverReturnedFailure, $recorder->sourceOf($first));
        self::assertSame(['HY000', 2006], $recorder->factsOf($first));
        $stranger = new RuntimeException('stranger');
        self::assertNull($recorder->sourceOf($stranger));
        self::assertSame([null, null], $recorder->factsOf($stranger));

        $unproven = new MatchedMutationFailureRecorder();
        $thrown = new RuntimeException('thrown');
        $unproven->record($thrown, Source::ExternalCallThrew, Site::SessionProbeQuery, null, 'HY000', null);
        self::assertSame([null, null], $unproven->factsOf($thrown), 'A state without its code is no proof.');
    }

    public function testACallbackIsMarkedStartedOnlyAfterItsPhaseWasEnteredAndRunsExactlyOnce(): void
    {
        $calls = 0;
        $pdo = self::pdo();
        [$thrown, $receipt] = self::root($pdo, static function () use (&$calls): string {
            ++$calls;

            return 'payload';
        });

        self::assertNull($thrown);
        self::assertSame(1, $calls);
        self::assertSame(Outcome::Committed, $receipt->transactionOutcome);
        self::assertNull($receipt->failureStage);
    }

    public function testARefusedCallbackPhaseEntryNeverRunsTheWorkAndStaysNotRunWithNoDriverCallAfterIt(): void
    {
        $open = true;
        $calls = 0;
        $pdo = self::pdo();
        $traceAtRefusal = null;
        $readsAtRefusal = null;
        [$thrown, $receipt] = self::root(
            $pdo,
            static function () use (&$calls): void {
                ++$calls;
            },
            static function () use (&$open): bool {
                return $open;
            },
            static function () use (&$open, $pdo, &$traceAtRefusal, &$readsAtRefusal): bool {
                $open = false; // The authority is really gone when the phase entry is refused.
                $traceAtRefusal = $pdo->trace;
                $readsAtRefusal = $pdo->diagnosticReads;

                return false;
            },
        );

        self::assertInstanceOf(\Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException::class, $thrown);
        self::assertSame(0, $calls, 'The work never ran.');
        self::assertSame(Operation::NotRun, $receipt->operationOutcome, 'No callback was dispatched.');
        self::assertSame(Stage::Callback, $receipt->failureStage);
        self::assertSame(Ownership::Owned, $receipt->ownership);
        self::assertSame(Outcome::Unknown, $receipt->transactionOutcome, 'START was acknowledged and no end was.');
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
        self::assertSame(Cleanup::Unconfirmed, $receipt->cleanupStatus);
        self::assertNotNull($traceAtRefusal);
        self::assertSame($traceAtRefusal, $pdo->trace, 'No probe, control, rollback or diagnostic followed the refusal.');
        self::assertSame($readsAtRefusal, $pdo->diagnosticReads, 'No diagnostic read followed the refusal.');
    }
}
