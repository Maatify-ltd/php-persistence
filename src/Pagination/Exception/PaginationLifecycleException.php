<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;

/**
 * Reports a lifecycle misuse of PdoOneShotPageReadAttempt detected by the
 * package: a repeated or reentrant call, and an explicit serialization or
 * restoration, which are deliberately refused.
 *
 * The refusal happens before any I/O and never replaces an earlier receipt. It
 * is a programming error of the caller, not a database failure and not an
 * ineligible-query report. It is never used for a genuine external Throwable,
 * which always escapes unchanged, including an external object of this same
 * type: provenance is the origin of the throw, not the caught type. The
 * private clone refusal is a PHP engine Error, not this type.
 */
final class PaginationLifecycleException extends SystemMaatifyException implements PhpPersistenceExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::MAATIFY_ERROR;
    }
}
