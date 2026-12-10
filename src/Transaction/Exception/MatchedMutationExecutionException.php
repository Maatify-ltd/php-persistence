<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum;

/**
 * A library-detected matched-mutation refusal, unacknowledged driver return or inconclusive check.
 *
 * Added in 1.2.0: the identity-only guarded non-strict path also rejects nonzero/malformed diagnostic counts
 * or an unacknowledged diagnostic return at Update. A conclusive nonzero count can reject an acknowledged
 * UPDATE even with confirmed undo; legitimate counted diagnostics can fail too. A count alone supplies
 * no SQLSTATE or driver code, and zero is not a lossless-storage proof or strict-mode equivalence.
 *
 * When the first failure is a genuine driver/Host Throwable it escapes unchanged; later cleanup never replaces it.
 * Captured driver evidence follows the existing rules. These diagnostics carry no SQL, values or server text.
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
