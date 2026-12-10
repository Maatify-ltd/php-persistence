<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptCleanupStatusEnum as Cleanup;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptConnectionObservationEnum as Observation;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum as HostAction;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum as Operation;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum as Transaction;
use PDOException;
use Throwable;

/**
 * @internal Collects the evidence of one transaction attempt and builds its
 * terminal receipt from it. Acknowledged ends and undos are monotonic: later
 * checks never erase them. An attempt that stops without a recorded terminal
 * state, for example when a suspended Fiber is destroyed, gets a conservative
 * receipt. settle() builds a snapshot of the current evidence and may be
 * repeated: a bound root takes an internal terminal snapshot before it hands
 * its authority back and rebuilds the final receipt after the handoff, so a
 * lost handoff is reflected. The public receipt is published once.
 */
final class TransactionAttemptEvidence
{
    private Ownership $ownership = Ownership::NotAdmitted;
    private Operation $operation = Operation::NotRun;
    private Transaction $transaction = Transaction::NotStarted;
    private Observation $observation = Observation::NotObserved;
    private HostAction $action = HostAction::None;
    private Stage $stage = Stage::Admission;
    private ?Stage $failureStage = null;
    private ?string $failureSqlState = null;
    private ?int $failureDriverCode = null;
    private ?Stage $cleanupStage = null;
    private ?string $cleanupSqlState = null;
    private ?int $cleanupDriverCode = null;
    private bool $cleanupUnresolved = false;
    private bool $cleanupDone = false;
    private bool $terminal = false;
    private bool $transactionMayExist = false;
    private bool $lost = false;
    private bool $handoffLost = false;
    private bool $thrownFacts = true;

    public function enter(Stage $stage): void
    {
        $this->stage = $stage;
    }

    /**
     * Records who owns the transaction scope of this attempt. A Host savepoint
     * runs inside a Host transaction that this attempt does not own, so that
     * transaction stays Unknown until the attempt observes it again.
     */
    public function own(Ownership $ownership): void
    {
        $this->ownership = $ownership;
        if ($ownership === Ownership::HostSavepoint) {
            // The Host transaction is unconfirmed until this attempt observes it again.
            $this->transaction = Transaction::Unknown;
        }
    }

    /** BEGIN was sent, so an owned transaction may exist until an end is acknowledged. */
    public function startSent(): void
    {
        $this->transactionMayExist = true;
    }

    /** The callback was invoked: its effect is unknown until a settlement is acknowledged. */
    public function callbackStarted(): void
    {
        $this->operation = Operation::Unknown;
    }

    /** Records an acknowledged owned end. It is never replaced by later evidence. */
    public function ended(Transaction $transaction, Operation $operation): void
    {
        $this->transaction = $transaction;
        $this->operation = $operation;
        $this->transactionMayExist = false;
    }

    /** Records an acknowledged undo to the Host operation savepoint. */
    public function undone(): void
    {
        $this->operation = Operation::LocalUndone;
    }

    /** Records work kept pending in a Host transaction confirmed active afterwards. */
    public function pendingHost(bool $workKept): void
    {
        if ($workKept) {
            $this->operation = Operation::PendingHost;
        }
        $this->transaction = Transaction::NotOwnedPending;
    }

    /** The same session was confirmed without the transaction this attempt ran in. */
    public function lost(): void
    {
        $this->lost = true;
        $this->transactionMayExist = false;
        $this->transaction = Transaction::Lost;
        // An acknowledged undo or end is kept; work that was only pending is now unknown.
        if ($this->operation === Operation::PendingHost) {
            $this->operation = Operation::Unknown;
        }
    }

    /**
     * Read-only live view for a bound root: Unknown once START was dispatched and no end was acknowledged,
     * otherwise the recorded state. Never mutates the evidence.
     */
    public function liveTransaction(): Transaction
    {
        return $this->transactionMayExist ? Transaction::Unknown : $this->transaction;
    }

    /** Whether a terminal state was recorded and it proves an idle, cleared connection with no Host action. */
    public function isIdleCleared(): bool
    {
        return $this->terminal && $this->observation === Observation::IdleObserved && $this->action === HostAction::None;
    }

    /**
     * The terminal authority handoff of a bound root was missing, stale or refused: acknowledged facts stay, the
     * receipt no longer claims a cleared connection, and no failure stage or driver code is invented for it.
     */
    public function handoffLost(): void
    {
        $this->handoffLost = true;
    }

    /**
     * Bound root: a Throwable that a step or cleanup call threw is never a source of driver codes, whatever its type
     * or properties (a Host handler can raise a PDOException of its own). Only the fresh same-handle facts that the
     * holder captured at the failing call (by return value, or, for an instrumented call, read from the emitting handle
     * when that call threw), with the authority still current, or, for the root admission, the facts the internal
     * admission record proved for that same exact failure, are used; otherwise they stay null.
     */
    public function boundaryFactsOnly(): void
    {
        $this->thrownFacts = false;
    }

    public function isLost(): bool
    {
        return $this->lost;
    }

    /**
     * Records the first failure with the driver facts captured at the failed
     * call. A later failure never replaces it.
     *
     * @param array{?string, ?int} $boundaryFacts Boundary facts: those the holder recorded at the failing call (by return value, or, for a bound holder's instrumented call, verified same-handle facts when it threw, only while the authority was current) or, for the root admission, those the admission record proved for that exact failure.
     * @param bool $thrownFacts False for a Throwable whose driver provenance is not proven (a bound root's Host callback
     *     or admission probe): no code is then taken from it, only from the boundary facts.
     */
    public function failed(Throwable $failure, array $boundaryFacts = [null, null], bool $thrownFacts = true): void
    {
        if ($this->failureStage !== null) {
            return;
        }
        $this->failureStage = $this->stage;
        [$this->failureSqlState, $this->failureDriverCode] = self::facts($failure, $boundaryFacts, $thrownFacts && $this->thrownFacts);
    }

    /**
     * Records the first cleanup command that failed, with its own driver
     * facts. A later cleanup failure never replaces it.
     *
     * @param array{?string, ?int} $boundaryFacts Facts the holder recorded at the failing cleanup call (by return value, or best-effort verified same-handle facts of a thrown instrumented call for a bound holder).
     */
    public function cleanupFailed(Stage $stage, Throwable $failure, array $boundaryFacts = [null, null]): void
    {
        if ($this->cleanupStage !== null) {
            return;
        }
        $this->cleanupStage = $stage;
        [$this->cleanupSqlState, $this->cleanupDriverCode] = self::facts($failure, $boundaryFacts, $this->thrownFacts);
    }

    /** Owed cleanup could not be attempted or authorized. No stage or facts are invented. */
    public function cleanupUnresolved(): void
    {
        $this->cleanupUnresolved = true;
    }

    /** Owed cleanup was performed and confirmed. A failed or unresolved cleanup still wins. */
    public function cleanupConfirmed(): void
    {
        $this->cleanupDone = true;
    }

    /** Terminal state of the attempt. Observation and action describe this attempt only. */
    public function finish(Observation $observation, HostAction $action): void
    {
        $this->observation = $observation;
        $this->action = $action;
        $this->terminal = true;
    }

    /**
     * Builds the receipt snapshot from the evidence recorded so far. BEGIN sent
     * without an acknowledged end makes the transaction Unknown and the cleanup
     * Unconfirmed. A failed or unresolved cleanup is Unconfirmed, never Confirmed.
     * Without a recorded terminal state the snapshot infers no additional,
     * unproved effect or connection state: the recorded operation outcome and
     * every acknowledged end or undo remain, while the connection observation
     * and Host action are conservatively reset to Unconfirmed and
     * StopAndReconcileConnection, a failure stage may be latched, and a pending
     * Host savepoint transaction observation may be downgraded to Unknown. A lost
     * handoff withdraws only the claim of a cleared connection; acknowledged ends
     * and undos stay. Repeated snapshots are supported at the finalization and
     * handoff boundary only; this is not a side-effect-free live polling API.
     * The receipt is evidence and grants no new authority over the connection.
     */
    public function settle(): TransactionAttemptSettlementDTO
    {
        if ($this->transactionMayExist) {
            // BEGIN was sent and no end was acknowledged, whatever the terminal path.
            $this->transaction = Transaction::Unknown;
        }
        $cleanup = Cleanup::NotNeeded;
        if ($this->transactionMayExist || $this->cleanupStage !== null || $this->cleanupUnresolved) {
            $cleanup = Cleanup::Unconfirmed;
        } elseif ($this->cleanupDone) {
            $cleanup = Cleanup::Confirmed;
        }
        if (! $this->terminal) {
            // No recorded terminal state: infer nothing further; recorded operation and acknowledged ends stay, the rest is conservatively reset.
            $this->failureStage ??= $this->stage === Stage::Admission ? Stage::Lifecycle : $this->stage;
            $this->observation = Observation::Unconfirmed;
            $this->action = HostAction::StopAndReconcileConnection;
            if ($this->ownership === Ownership::HostSavepoint && $this->transaction === Transaction::NotOwnedPending) {
                $this->transaction = Transaction::Unknown;
            }
            if ($cleanup !== Cleanup::Confirmed) {
                $cleanup = Cleanup::Unconfirmed;
            }
        }

        if ($this->handoffLost) {
            // Acknowledged ends and undos stay; only the claim of a cleared connection is withdrawn.
            $this->observation = $this->observation === Observation::NotObserved ? Observation::NotObserved : Observation::Unconfirmed;
            $this->action = HostAction::StopAndReconcileConnection;
        }

        return new TransactionAttemptSettlementDTO(
            $this->ownership,
            $this->operation,
            $this->transaction,
            $this->observation,
            $this->action,
            $this->failureStage,
            $cleanup,
            $this->failureSqlState,
            $this->failureDriverCode,
            $this->cleanupStage,
            $this->cleanupSqlState,
            $this->cleanupDriverCode,
        );
    }

    /**
     * Accepts only a well-formed SQLSTATE and a positive driver code. For a
     * non-bound attempt a thrown PDOException carries its own errorInfo; any
     * other Throwable uses only the facts recorded at a holder call. A bound
     * root never takes a code from a thrown object ($thrownFacts false): it
     * uses only the boundary facts its holder verified at the failing call.
     *
     * @param array{?string, ?int} $boundaryFacts Boundary facts of the failing call (holder facts, or the admission record's facts for the root admission).
     * @return array{?string, ?int}
     */
    private static function facts(Throwable $failure, array $boundaryFacts, bool $thrownFacts = true): array
    {
        $info = $boundaryFacts;
        if ($thrownFacts && $failure instanceof PDOException) {
            try {
                $thrown = $failure->errorInfo;
                $info = is_array($thrown) ? $thrown : $boundaryFacts;
            } catch (Throwable) {
                // An extensible Host class may throw from the diagnostic accessor: it never replaces the first Throwable.
                $info = $boundaryFacts;
            }
        }
        $state = $info[0] ?? null;
        $code = $info[1] ?? null;

        return [
            is_string($state) && preg_match('/\A[0-9A-Z]{5}\z/', $state) === 1 && $state !== '00000' ? $state : null,
            is_int($code) && $code > 0 ? $code : null,
        ];
    }
}
