<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\DTO;

use JsonSerializable;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptCleanupStatusEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptConnectionObservationEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptFailureStageEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum;

/**
 * Immutable, data-only evidence from one finished transaction attempt.
 *
 * Observations describe what this attempt saw. They never authorize reuse of
 * a pooled connection. Driver facts are the SQLSTATE and numeric driver code
 * only, captured at the failed call before any further SQL. It never holds a
 * driver object, message, exception or payload.
 */
final readonly class TransactionAttemptSettlementDTO implements JsonSerializable
{
    /**
     * @param TransactionAttemptOwnershipEnum $ownership Who owned the transaction scope of the attempt.
     * @param TransactionAttemptOperationOutcomeEnum $operationOutcome Evidence about the effect of the callback work.
     * @param TransactionAttemptTransactionOutcomeEnum $transactionOutcome Evidence about the whole transaction, independently of the operation.
     * @param TransactionAttemptConnectionObservationEnum $connectionObservation Last observed connection state.
     * @param TransactionAttemptHostActionEnum $hostAction Recovery required from the Host by this attempt.
     * @param ?TransactionAttemptFailureStageEnum $failureStage First failed stage, or null after a normal return.
     * @param TransactionAttemptCleanupStatusEnum $cleanupStatus Whether cleanup required by a failure was evidenced.
     * @param ?string $failureSqlState SQLSTATE of the first failure when captured from the driver.
     * @param ?int $failureDriverCode Numeric driver code of the first failure when available.
     * @param ?TransactionAttemptFailureStageEnum $cleanupFailureStage Stage at which required cleanup stopped.
     * @param ?string $cleanupSqlState SQLSTATE of the cleanup failure when captured from the driver.
     * @param ?int $cleanupDriverCode Numeric driver code of the cleanup failure when available.
     */
    public function __construct(
        public TransactionAttemptOwnershipEnum $ownership,
        public TransactionAttemptOperationOutcomeEnum $operationOutcome,
        public TransactionAttemptTransactionOutcomeEnum $transactionOutcome,
        public TransactionAttemptConnectionObservationEnum $connectionObservation,
        public TransactionAttemptHostActionEnum $hostAction,
        public ?TransactionAttemptFailureStageEnum $failureStage,
        public TransactionAttemptCleanupStatusEnum $cleanupStatus,
        public ?string $failureSqlState,
        public ?int $failureDriverCode,
        public ?TransactionAttemptFailureStageEnum $cleanupFailureStage,
        public ?string $cleanupSqlState,
        public ?int $cleanupDriverCode,
    ) {}

    /**
     * Publishes stable evidence codes independently from the enum case names.
     *
     * @return array{ownership: string, operationOutcome: string, transactionOutcome: string, connectionObservation: string, hostAction: string, failureStage: ?string, cleanupStatus: string, failureSqlState: ?string, failureDriverCode: ?int, cleanupFailureStage: ?string, cleanupSqlState: ?string, cleanupDriverCode: ?int}
     */
    public function jsonSerialize(): array
    {
        return [
            'ownership' => $this->ownership->value,
            'operationOutcome' => $this->operationOutcome->value,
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
