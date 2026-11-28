<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\DTO;

use JsonSerializable;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum;

/** Immutable, data-only evidence from one finished matched mutation attempt. */
final readonly class MatchedMutationSettlementDTO implements JsonSerializable
{
    /**
     * @param MatchedMutationOperationOutcomeEnum $operationOutcome Confirmed effect of this operation or the absence of evidence.
     * @param MatchedMutationTransactionOutcomeEnum $transactionOutcome Evidence about the whole transaction independently of the operation.
     * @param MatchedMutationDispositionEnum $disposition Evidence about this PDO resource at the end of this attempt. It cannot authorize separate work.
     * @param ?MatchedMutationFailureStageEnum $failureStage First failed stage, or null on a normal return.
     * @param ?string $sqlState SQLSTATE from the first failure when captured from the driver.
     * @param ?int $driverCode Numeric driver code from the first failure when available.
     */
    public function __construct(
        public MatchedMutationOperationOutcomeEnum $operationOutcome,
        public MatchedMutationTransactionOutcomeEnum $transactionOutcome,
        public MatchedMutationDispositionEnum $disposition,
        public ?MatchedMutationFailureStageEnum $failureStage,
        public ?string $sqlState,
        public ?int $driverCode,
    ) {}

    /**
     * Publishes stable evidence codes independently from the enum case names.
     *
     * @return array{operationOutcome: string, transactionOutcome: string, disposition: string, failureStage: ?string, sqlState: ?string, driverCode: ?int}
     */
    public function jsonSerialize(): array
    {
        return [
            'operationOutcome' => $this->operationOutcome->value,
            'transactionOutcome' => $this->transactionOutcome->value,
            'disposition' => $this->disposition->value,
            'failureStage' => $this->failureStage?->value,
            'sqlState' => $this->sqlState,
            'driverCode' => $this->driverCode,
        ];
    }
}
