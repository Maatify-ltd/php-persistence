<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Repository;

use Maatify\PhpPersistence\Pagination\DTO\PageReadSettlementDTO;
use Maatify\PhpPersistence\Pagination\Enum\PageReadCleanupStatusEnum as Cleanup;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConnectionObservationEnum as Observation;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConsistencyEnum as Consistency;
use Maatify\PhpPersistence\Pagination\Enum\PageReadFailureStageEnum as Stage;
use Maatify\PhpPersistence\Pagination\Enum\PageReadHostActionEnum as HostAction;
use Maatify\PhpPersistence\Pagination\Enum\PageReadScopeEnum as Scope;
use Maatify\PhpPersistence\Pagination\Enum\PageReadTransactionOutcomeEnum as Outcome;
use PDOException;
use Throwable;

/**
 * @internal Collects the evidence of one page read attempt and builds its
 * terminal receipt once. Acknowledged ends are monotonic: later checks never
 * erase them. An attempt that stops without a recorded terminal state, for
 * example when a suspended Fiber is destroyed, gets a conservative receipt.
 */
final class PageReadEvidence
{
    private Scope $scope = Scope::NotAdmitted;
    private Consistency $consistency = Consistency::NotEstablished;
    private Outcome $outcome = Outcome::NotStarted;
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

    public function enter(Stage $stage): void
    {
        $this->stage = $stage;
    }

    /**
     * Records the transaction scope this attempt runs in. A Host-managed scope
     * belongs to the Host, so its outcome is NotOwned from the start and the
     * attempt never claims to have committed or rolled it back. Recording the
     * scope is evidence only: it grants neither the attempt nor the Host any
     * new authority over the connection.
     */
    public function scope(Scope $scope): void
    {
        $this->scope = $scope;
        if ($scope === Scope::HostManaged) {
            $this->outcome = Outcome::NotOwned;
        }
    }

    /** START was sent, so an owned transaction may exist until an end is acknowledged. */
    public function startSent(): void
    {
        $this->transactionMayExist = true;
    }

    /** Records an acknowledged owned end. It is never replaced by later evidence. */
    public function acknowledged(Outcome $outcome): void
    {
        $this->outcome = $outcome;
        $this->transactionMayExist = false;
    }

    /**
     * Records the first failure with the driver facts captured at the failed
     * call. A later failure never replaces it.
     *
     * @param array{?string, ?int} $boundaryFacts Facts recorded at the holder call that reported failure by return value; null otherwise.
     * @param Stage|null $stage The failed operation when it differs from the current stage, such as a tracked cursor release.
     */
    public function failed(Throwable $failure, array $boundaryFacts = [null, null], ?Stage $stage = null): void
    {
        if ($this->failureStage !== null) {
            return;
        }
        $this->failureStage = $stage ?? $this->stage;
        [$this->failureSqlState, $this->failureDriverCode] = self::facts($failure, $boundaryFacts);
    }

    /**
     * Latches the first failure as thrown by the Host mapper: a Read failure
     * with no driver facts. The mapper's Throwable is external, so its
     * diagnostics are not read and no code is taken from it, even when it is a
     * PDOException with valid errorInfo. A failure already recorded is never
     * replaced, and a later failed() call for the same Throwable is a no-op.
     */
    public function mapperFailed(): void
    {
        if ($this->failureStage !== null) {
            return;
        }
        $this->failureStage = Stage::Read;
    }

    /**
     * Records the first cleanup command that failed, with its own driver
     * facts. A later cleanup failure never replaces it.
     *
     * @param array{?string, ?int} $boundaryFacts
     */
    public function cleanupFailed(Stage $stage, Throwable $failure, array $boundaryFacts = [null, null]): void
    {
        if ($this->cleanupStage !== null) {
            return;
        }
        $this->cleanupStage = $stage;
        [$this->cleanupSqlState, $this->cleanupDriverCode] = self::facts($failure, $boundaryFacts);
    }

    /** Required cleanup could not be attempted, for example a cursor whose release already failed. No stage or facts are invented. */
    public function cleanupUnresolved(): void
    {
        $this->cleanupUnresolved = true;
    }

    /** Required cleanup was performed and confirmed. A failed or unresolved cleanup still wins. */
    public function cleanupConfirmed(): void
    {
        $this->cleanupDone = true;
    }

    /** Terminal state of the attempt. Observation and action describe this attempt only. */
    public function finish(Consistency $consistency, Observation $observation, HostAction $action): void
    {
        $this->consistency = $consistency;
        $this->observation = $observation;
        $this->action = $action;
        $this->terminal = true;
    }

    /**
     * Builds the receipt from the evidence recorded so far. It is conservative:
     * - START sent without an acknowledged end makes the outcome Unknown and
     *   the cleanup Unconfirmed, whatever the terminal path;
     * - a cleanup that failed or could not be attempted is Unconfirmed, and
     *   only otherwise-clean, confirmed cleanup is reported as Confirmed;
     * - an attempt with no recorded terminal state (for example a destroyed
     *   suspended Fiber) claims nothing about consistency or the connection
     *   and asks the Host to stop and reconcile it.
     * Acknowledged ends are never erased. The receipt is evidence for the
     * Host; it creates no authority to keep using the connection.
     */
    public function settle(): PageReadSettlementDTO
    {
        $cleanup = Cleanup::NotNeeded;
        if ($this->transactionMayExist) {
            // START was sent and no end was acknowledged, whatever the terminal path.
            $this->outcome = Outcome::Unknown;
        }
        if ($this->transactionMayExist || $this->cleanupStage !== null || $this->cleanupUnresolved) {
            // An owned scope that may still be open, or cleanup that failed or could not be attempted.
            $cleanup = Cleanup::Unconfirmed;
        } elseif ($this->cleanupDone) {
            $cleanup = Cleanup::Confirmed;
        }
        if (! $this->terminal) {
            // No recorded terminal state: claim nothing about consistency or the connection.
            $this->failureStage ??= $this->stage === Stage::Admission ? Stage::Lifecycle : $this->stage;
            $this->consistency = Consistency::NotEstablished;
            $this->observation = Observation::Unconfirmed;
            $this->action = HostAction::StopAndReconcileConnection;
            if ($cleanup !== Cleanup::Confirmed) {
                $cleanup = Cleanup::Unconfirmed;
            }
        }

        return new PageReadSettlementDTO(
            $this->scope,
            $this->consistency,
            $this->outcome,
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
     * Accepts only a well-formed SQLSTATE and a positive driver code. Invents nothing.
     *
     * A thrown driver error carries its own errorInfo. Any other Throwable
     * uses only the facts recorded at a holder call that reported failure.
     * Reading that diagnostic is best effort and happens once: an extensible
     * Host class may throw from its accessor, and that secondary failure
     * never replaces the first Throwable or interrupts cleanup. The boundary
     * facts, or no facts at all, are used instead; no code is invented.
     *
     * @param array{?string, ?int} $boundaryFacts
     * @return array{?string, ?int}
     */
    private static function facts(Throwable $failure, array $boundaryFacts): array
    {
        $info = $boundaryFacts;
        if ($failure instanceof PDOException) {
            try {
                $thrown = $failure->errorInfo;
                $info = is_array($thrown) ? $thrown : $boundaryFacts;
            } catch (Throwable) {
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
