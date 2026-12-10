<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\DTO;

use JsonSerializable;
use Maatify\PhpPersistence\Pagination\Enum\PageReadCleanupStatusEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConnectionObservationEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConsistencyEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadFailureStageEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadHostActionEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadScopeEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadTransactionOutcomeEnum;

/**
 * Immutable, data-only evidence from one finished page read attempt.
 *
 * Observations describe what this attempt saw. They never authorize reuse of
 * a pooled connection. Driver facts are the SQLSTATE and numeric driver code
 * only, captured at the failed call before any further SQL, best effort. A
 * failure thrown by the Host mapper has none, even when it is a PDOException
 * with readable diagnostics.
 */
final readonly class PageReadSettlementDTO implements JsonSerializable
{
    /**
     * @param PageReadScopeEnum $scope Who managed the transaction scope of the read.
     * @param PageReadConsistencyEnum $consistency Consistency evidence for a returned page.
     * @param PageReadTransactionOutcomeEnum $transactionOutcome Evidence about the transaction this attempt owned.
     * @param PageReadConnectionObservationEnum $connectionObservation Last observed connection state.
     * @param PageReadHostActionEnum $hostAction Recovery required from the Host by this attempt.
     * @param ?PageReadFailureStageEnum $failureStage First failed stage, or null after a returned page.
     * @param PageReadCleanupStatusEnum $cleanupStatus Whether cleanup required by a failure was evidenced.
     * @param ?string $failureSqlState SQLSTATE of the first failure when captured from the driver.
     * @param ?int $failureDriverCode Numeric driver code of the first failure when available.
     * @param ?PageReadFailureStageEnum $cleanupFailureStage Stage at which required cleanup stopped.
     * @param ?string $cleanupSqlState SQLSTATE of the cleanup failure when captured from the driver.
     * @param ?int $cleanupDriverCode Numeric driver code of the cleanup failure when available.
     */
    public function __construct(
        public PageReadScopeEnum $scope,
        public PageReadConsistencyEnum $consistency,
        public PageReadTransactionOutcomeEnum $transactionOutcome,
        public PageReadConnectionObservationEnum $connectionObservation,
        public PageReadHostActionEnum $hostAction,
        public ?PageReadFailureStageEnum $failureStage,
        public PageReadCleanupStatusEnum $cleanupStatus,
        public ?string $failureSqlState,
        public ?int $failureDriverCode,
        public ?PageReadFailureStageEnum $cleanupFailureStage,
        public ?string $cleanupSqlState,
        public ?int $cleanupDriverCode,
    ) {}

    /**
     * Publishes stable evidence codes independently from the enum case names.
     *
     * @return array{scope: string, consistency: string, transactionOutcome: string, connectionObservation: string, hostAction: string, failureStage: ?string, cleanupStatus: string, failureSqlState: ?string, failureDriverCode: ?int, cleanupFailureStage: ?string, cleanupSqlState: ?string, cleanupDriverCode: ?int}
     */
    public function jsonSerialize(): array
    {
        return [
            'scope' => $this->scope->value,
            'consistency' => $this->consistency->value,
            'transactionOutcome' => $this->transactionOutcome->value,
            'connectionObservation' => $this->connectionObservation->value,
            'hostAction' => $this->hostAction->value,
            'failureStage' => $this->failureStage?->value,
            'cleanupStatus' => $this->cleanupStatus->value,
            'failureSqlState' => $this->failureSqlState,
            'failureDriverCode' => $this->failureDriverCode,
            'cleanupFailureStage' => $this->cleanupFailureStage?->value,
            'cleanupSqlState' => $this->cleanupSqlState,
            'cleanupDriverCode' => $this->cleanupDriverCode,
        ];
    }
}
