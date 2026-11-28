<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum;

/**
 * An unacknowledged driver return or inconclusive check in a matched mutation.
 *
 * Driver and Host throwables escape unchanged. The diagnostics here never
 * carry SQL, values or the server error message.
 */
final class MatchedMutationExecutionException extends SystemMaatifyException implements PhpPersistenceExceptionInterface
{
    /**
     * @param string $message Library-owned explanation without driver text or input values.
     * @param MatchedMutationFailureStageEnum $failureStage The first failed stage.
     * @param ?string $sqlState SQLSTATE when the driver supplied it.
     * @param ?int $driverCode Numeric code when the driver supplied it.
     */
    public function __construct(
        string $message,
        public readonly MatchedMutationFailureStageEnum $failureStage,
        public readonly ?string $sqlState = null,
        public readonly ?int $driverCode = null,
    ) {
        parent::__construct($message);
    }

    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::MAATIFY_ERROR;
    }
}
