<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use PDO;
use SensitiveParameter;
use Throwable;

/**
 * Drives the single matched mutation window and separates acknowledgements from subsequent confirmation.
 *
 * @internal The public attempt owns eligibility, one-shot lifecycle and connection claim.
 * @phpstan-import-type Session from MatchedMutationDriver
 */
final class MatchedMutationExecution
{
    private readonly MatchedMutationDriver $driver;
    /** @var Session|null */
    private ?array $session = null;
    private bool $host = false;
    private bool $automatic = false;
    private bool $strict = false;
    private bool $allowGuardedNonStrict = false;
    private bool $guardCountedDiagnostics = false;
    private Effect $effect = Effect::NotRun;
    private Transaction $transaction = Transaction::Unknown;
    private Disposition $disposition = Disposition::DiscardRequired;
    private Stage $stage = Stage::Probe;
    private ?Stage $failureStage = null;
    private ?string $sqlState = null;
    private ?int $driverCode = null;
    private ?MatchedMutationSettlementDTO $receipt = null;

    /**
     * @param (\Closure(): bool)|null $gate Memory-only authority check of a bound attempt, passed to the driver.
     *     Null is the published unbound behavior.
     * @param MatchedMutationFailureRecorder|null $recorder Bound path only: records where the first Throwable of this
     *     operation occurred. Null is the published unbound behavior.
     * @param Session|null $enclosing Bound operation under an owning frame only: the frame's verified session snapshot.
     *     The operation's own admission probe must observe exactly this session before any transaction control, so its
     *     usable end proves continuity with the enclosing resource. Null keeps every published and top-level behavior.
     */
    public function __construct(
        #[SensitiveParameter]
        private readonly PDO $pdo,
        ?\Closure $gate = null,
        private readonly ?MatchedMutationFailureRecorder $recorder = null,
        private readonly ?array $enclosing = null,
    ) {
        $this->driver = new MatchedMutationDriver($pdo, $gate, $recorder);
    }

    /**
     * Records a Throwable the library itself created at this actual check, on the bound path only.
     *
     * @template T of \Throwable
     * @param T $failure
     * @return T
     */
    private function detected(\Throwable $failure, Site $site): \Throwable
    {
        $this->recorder?->record($failure, Source::LibraryDetected, $site);

        return $failure;
    }

    /**
     * @param non-empty-array<string, int|string|bool|null> $assignments Already validated against the plan.
     */
    public function run(
        SafeMatchedMutationPlan $plan,
        int $key,
        #[SensitiveParameter]
        array $assignments,
        Ownership $ownership,
    ): bool {
        return $this->runTarget(MatchedMutationTarget::legacy($plan, $key), $assignments, $ownership);
    }

    /**
     * Runs the one window for a normalized target. A null ownership selects Owned or JoinHost
     * at admission from the proven transaction state, never by falling back after a refusal.
     *
     * @param non-empty-array<string, int|string|bool|null> $assignments Already validated against the plan.
     * @param bool $allowGuardedNonStrict Opts only an identity target into otherwise eligible non-strict admission
     *     and counted-diagnostic guarding, including qualified empty-mode normalization at each confirmation.
     *     Ignored for legacy targets; false keeps strict-only admission. Eligible strict calls do not add
     *     diagnostic SQL. Ownership, claim, first-failure precedence and settlement use the same window.
     */
    public function runTarget(
        #[SensitiveParameter]
        MatchedMutationTarget $target,
        #[SensitiveParameter]
        array $assignments,
        ?Ownership $ownership,
        bool $allowGuardedNonStrict = false,
    ): bool {
        $this->allowGuardedNonStrict = !$target->isLegacy() && $allowGuardedNonStrict;
        $this->strict = !$target->isLegacy();
        $this->automatic = $ownership === null;
        $this->host = $ownership === Ownership::JoinHost;

        try {
            $this->admit();
            $scope = $this->openWindow();
            $this->confirm(active: true, stage: Stage::Confirmation);
            $this->effect = Effect::NoWrite;
            try {
                $this->stage = Stage::Read;
                $matched = $this->driver->readTarget($target);
                if (!$matched) {
                    $this->effect = Effect::NoMatch;
                }
                $this->confirm(active: true, stage: Stage::Probe);

                if ($matched) {
                    $this->stage = Stage::Update;
                    $this->driver->updateTarget($target, $assignments, function (): void {
                        $this->effect = Effect::Unknown;
                    }, $this->guardCountedDiagnostics);
                    $this->confirm(active: true, stage: Stage::Probe);
                }
            } catch (Throwable $failure) {
                if ($this->failedDuringWorkload()) {
                    $this->recover($scope, $failure);
                }

                throw $failure;
            }

            if ($scope === null) {
                $this->finishOwned(commit: $matched);
            } elseif ($matched) {
                $this->releaseMatched($scope);
            } else {
                $this->undoLocal($scope);
            }

            return $matched;
        } catch (Throwable $failure) {
            $this->rememberFailure($failure);

            throw $failure;
        } finally {
            $this->receipt = new MatchedMutationSettlementDTO(
                $this->effect,
                $this->transaction,
                $this->disposition,
                $this->failureStage,
                $this->sqlState,
                $this->driverCode,
            );
        }
    }

    /** Supplies the terminal receipt to the public attempt before it releases the claim. */
    public function settlement(): ?MatchedMutationSettlementDTO
    {
        return $this->receipt;
    }

    /**
     * Admission: proves the session and its settings before any transaction
     * control or recovery SQL, and records them as the fingerprint every later
     * confirmation must match. Inside an enclosing resource scope, a session
     * that is not that scope's verified session, or an activity that
     * contradicts the scope, retires the operation and stops the frame; it is
     * never an ordinary refusal. Settings or state ineligible for the selected
     * ownership are a NoAccess refusal that granted no authority. Nothing here
     * authorizes reuse of the connection by itself.
     */
    private function admit(): void
    {
        [$session, $active] = $this->strict ? $this->inspectStable() : $this->inspectPublished();
        if ($this->enclosing !== null && $session !== $this->enclosing) {
            // Not the enclosing frame's resource: no transaction control, no recovery SQL; the operation is retired.
            throw $this->detected(new MatchedMutationExecutionException('The matched mutation session is not the enclosing resource scope\'s verified session.', Stage::Probe), Site::AdmissionEligibility);
        }
        if ($this->enclosing !== null && $active !== $this->host) {
            // The same session, but its positively observed activity contradicts the already qualified enclosing frame
            // (idle for a Basic scope, active inside a root). That is a loss of the enclosing resource, never an ordinary
            // NoAccess refusal: no transaction control, no recovery SQL; the operation is retired and the frame stopped.
            $this->transaction = $this->host ? Transaction::HostLost : Transaction::Unknown;

            throw $this->detected(new MatchedMutationExecutionException('The enclosing resource scope\'s expected transaction state was contradicted at admission.', Stage::Probe), Site::AdmissionEligibility);
        }

        $modes = explode(',', $session['sqlMode']);
        $strictSql = in_array('STRICT_TRANS_TABLES', $modes, true) || in_array('STRICT_ALL_TABLES', $modes, true);
        if ($active !== $this->host
            || (!$this->host && $session['autocommit'] !== 1)
            || !in_array($session['isolation'], ['READ-COMMITTED', 'REPEATABLE-READ'], true)
            || (!$strictSql && !$this->allowGuardedNonStrict)
            || $session['readOnly'] !== 0
            || $session['foreignKeys'] !== 1
            || $session['uniqueChecks'] !== 1
        ) {
            $this->stage = Stage::Admission;
            $this->transaction = Transaction::NotObserved;
            $this->disposition = Disposition::NoAccess;

            throw $this->detected(new InvalidTransactionConfigurationException('Connection settings or transaction state are ineligible for the selected ownership.'), Site::AdmissionEligibility);
        }

        $this->guardCountedDiagnostics = !$strictSql;
        $this->session = $session;
    }

    /**
     * The published path keeps its documented order: only a JoinHost admission reads the activity hint before the probe.
     *
     * @return array{Session, bool}
     */
    private function inspectPublished(): array
    {
        $priorHostActivity = $this->host && $this->driver->activityHint();
        [$session, $active] = $this->driver->inspect(Stage::Probe);

        if ($priorHostActivity && !$active) {
            $this->transaction = Transaction::HostLost;

            throw new MatchedMutationExecutionException('The Host transaction ended before admission.', Stage::Probe);
        }

        return [$session, $active];
    }

    /**
     * The identity path, automatic or explicit, requires a stable state across the admission probes before any
     * transaction control. A change is alias activity or loss and retires the connection. Only after stability is
     * proven does an automatic call select its mode and an explicit call compare it with the requested mode.
     *
     * @return array{Session, bool}
     */
    private function inspectStable(): array
    {
        $priorActivity = $this->driver->activityHint();
        [$session, $active] = $this->driver->inspect(Stage::Probe, $this->allowGuardedNonStrict);

        if ($priorActivity !== $active) {
            $this->transaction = $priorActivity ? Transaction::HostLost : Transaction::Unknown;

            throw $this->detected(new MatchedMutationExecutionException('The transaction state changed while the matched mutation was admitted.', Stage::Probe), Site::AdmissionEligibility);
        }
        if ($this->automatic) {
            $this->host = $active;
        }

        return [$session, $active];
    }

    /**
     * Opens the one window: START for an owned transaction (returns null), or a
     * savepoint inside the Host transaction (returns its scope). Ownership of
     * the enclosing transaction is not changed.
     */
    private function openWindow(): ?SavepointScope
    {
        if ($this->host) {
            $this->stage = Stage::Savepoint;

            return SavepointScope::open($this->pdo, function (string $sql): void {
                $this->driver->control($sql, $this->stage);
            });
        }

        $this->stage = Stage::Begin;
        $this->driver->control(ProtectedTransactionDriver::START, $this->stage);

        return null;
    }

    /**
     * Re-inspects the same session and requires the admitted settings and the
     * expected activity. A different session or settings, or an unexpected
     * activity, is a detected failure and the connection stays unconfirmed.
     * HostLost is recorded only when the session fingerprint matched and the
     * activity then disagreed on a Host scope that is observed inactive; it is
     * never inferred from a different session or settings. The stage is recorded
     * first, so a later first-failure record names this check.
     */
    private function confirm(bool $active, Stage $stage): void
    {
        $this->stage = $stage;
        [$session, $observedActivity] = $this->driver->inspect($stage, $this->allowGuardedNonStrict);
        if ($session !== $this->session) {
            throw $this->detected(new MatchedMutationExecutionException('The matched mutation session or its settings could not be confirmed.', $stage), Site::Confirmation);
        }
        if ($observedActivity !== $active) {
            if ($this->host && !$observedActivity) {
                $this->transaction = Transaction::HostLost;
            }

            throw $this->detected(new MatchedMutationExecutionException('The expected matched mutation transaction state could not be confirmed.', $stage), Site::Confirmation);
        }
    }

    /**
     * Ends the owned transaction with an explicit COMMIT or ROLLBACK. The
     * outcome is recorded only after the control statement was acknowledged,
     * so a failed end claims nothing. An effect not yet known becomes the
     * acknowledged end. The idle disposition is granted only after the same
     * session was confirmed idle again.
     */
    private function finishOwned(bool $commit): void
    {
        $this->stage = $commit ? Stage::Commit : Stage::Rollback;
        $this->driver->control(
            $commit ? ProtectedTransactionDriver::COMMIT : ProtectedTransactionDriver::ROLLBACK,
            $this->stage,
        );
        $this->transaction = $commit ? Transaction::Committed : Transaction::RolledBack;
        if ($this->effect === Effect::Unknown) {
            $this->effect = $commit ? Effect::Committed : Effect::RolledBack;
        }
        $this->confirm(active: false, stage: Stage::Confirmation);
        $this->disposition = Disposition::IdleConfirmed;
    }

    /**
     * Matched row inside a Host transaction: releases the window's savepoint,
     * confirms the same Host transaction is still active, and records the
     * effect as pending in the Host's transaction, never as committed. A failed
     * release rethrows the first failure. The bounded local undo is attempted
     * only when recover() finds that probing is still allowed
     * (mayProbeAfter()) and a fresh confirmation succeeds, so no undo is promised
     * when that eligibility is not proved. The first Throwable and the
     * acknowledged evidence are kept either way.
     */
    private function releaseMatched(SavepointScope $scope): void
    {
        $this->stage = Stage::Release;
        try {
            $scope->releaseStrict();
        } catch (Throwable $failure) {
            $this->recover($scope, $failure);

            throw $failure;
        }

        $this->confirm(active: true, stage: Stage::Confirmation);
        $this->effect = Effect::PendingHost;
        $this->confirmHostDisposition();
    }

    /**
     * No match inside a Host transaction, or a bounded recovery: rolls back to
     * the window's savepoint and releases it, confirming the same active Host
     * transaction after each step. The effect is recorded as locally undone
     * only if it was not already known. The Host transaction stays the Host's.
     */
    private function undoLocal(SavepointScope $scope): void
    {
        $this->stage = Stage::RollbackTo;
        $scope->rollbackStrict();
        if ($this->effect === Effect::Unknown) {
            $this->effect = Effect::LocalUndone;
        }
        $this->confirm(active: true, stage: Stage::Confirmation);
        $this->stage = Stage::Release;
        $scope->releaseStrict();
        $this->confirm(active: true, stage: Stage::Confirmation);
        $this->confirmHostDisposition();
    }

    private function confirmHostDisposition(): void
    {
        $this->transaction = Transaction::HostActive;
        $this->disposition = Disposition::HostActiveConfirmed;
    }

    /**
     * Attempts a single bounded undo only after a fresh proof. The primary
     * throwable and its diagnostics survive every cleanup failure.
     */
    private function recover(?SavepointScope $scope, Throwable $failure): void
    {
        $this->rememberFailure($failure);
        if (!$this->driver->mayProbeAfter()) {
            return;
        }

        try {
            $this->confirm(active: true, stage: Stage::Probe);
            if ($scope === null) {
                $this->finishOwned(commit: false);
            } else {
                $this->undoLocal($scope);
            }
        } catch (Throwable) {
            // Acknowledged effects are retained. Unconfirmed resources remain retired.
        }
    }

    /** Only failures in a workload call, not a failed probe, can allow a new cleanup probe. */
    private function failedDuringWorkload(): bool
    {
        return $this->stage === Stage::Read || $this->stage === Stage::Update;
    }

    private function rememberFailure(Throwable $failure): void
    {
        if ($this->failureStage === null) {
            $this->failureStage = $this->stage;
            [$this->sqlState, $this->driverCode] = $this->driver->evidenceFor($failure);
        }
    }
}
