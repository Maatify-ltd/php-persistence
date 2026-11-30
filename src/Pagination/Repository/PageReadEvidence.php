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
    private Cleanup $cleanup = Cleanup::NotNeeded;
    private ?string $failureSqlState = null;
    private ?int $failureDriverCode = null;
    private ?Stage $cleanupStage = null;
    private ?string $cleanupSqlState = null;
    private ?int $cleanupDriverCode = null;
    private bool $terminal = false;
    private bool $transactionMayExist = false;

    public function enter(Stage $stage): void
    {
        $this->stage = $stage;
    }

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
     * Records the first failure with the driver facts available at that point.
     *
     * @param array{?string, ?int} $fallbackFacts Driver facts read locally after a failure reported without a driver throwable.
     */
    public function failed(Throwable $failure, array $fallbackFacts = [null, null]): void
    {
        if ($this->failureStage !== null) {
            return;
        }
        $this->failureStage = $this->stage;
        [$this->failureSqlState, $this->failureDriverCode] = self::facts($failure, $fallbackFacts);
    }

    /**
     * Records the stage and driver facts at which required cleanup stopped.
     *
     * @param array{?string, ?int} $fallbackFacts
     */
    public function cleanupFailed(Stage $stage, Throwable $failure, array $fallbackFacts = [null, null]): void
    {
        $this->cleanup = Cleanup::Unconfirmed;
        $this->cleanupStage = $stage;
        [$this->cleanupSqlState, $this->cleanupDriverCode] = self::facts($failure, $fallbackFacts);
    }

    public function cleanupConfirmed(): void
    {
        $this->cleanup = Cleanup::Confirmed;
    }

    /** Terminal state of the attempt. Observation and action describe this attempt only. */
    public function finish(Consistency $consistency, Observation $observation, HostAction $action): void
    {
        $this->consistency = $consistency;
        $this->observation = $observation;
        $this->action = $action;
        $this->terminal = true;
    }

    public function settle(): PageReadSettlementDTO
    {
        if ($this->transactionMayExist) {
            // START was sent and no end was acknowledged, whatever the terminal path.
            $this->outcome = Outcome::Unknown;
        }
        if (! $this->terminal) {
            // No recorded terminal state: claim nothing about consistency or the connection.
            $this->failureStage ??= $this->stage === Stage::Admission ? Stage::Lifecycle : $this->stage;
            $this->consistency = Consistency::NotEstablished;
            $this->observation = Observation::Unconfirmed;
            $this->action = HostAction::StopAndReconcileConnection;
            if ($this->cleanup !== Cleanup::Confirmed) {
                $this->cleanup = Cleanup::Unconfirmed;
            }
        }

        return new PageReadSettlementDTO(
            $this->scope,
            $this->consistency,
            $this->outcome,
            $this->observation,
            $this->action,
            $this->failureStage,
            $this->cleanup,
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
     * @param array{?string, ?int} $fallback
     * @return array{?string, ?int}
     */
    private static function facts(Throwable $failure, array $fallback): array
    {
        $info = $failure instanceof PDOException && is_array($failure->errorInfo) ? $failure->errorInfo : $fallback;
        $state = $info[0] ?? null;
        $code = $info[1] ?? null;

        return [
            is_string($state) && preg_match('/\A[0-9A-Z]{5}\z/', $state) === 1 && $state !== '00000' ? $state : null,
            is_int($code) && $code > 0 ? $code : null,
        ];
    }
}
