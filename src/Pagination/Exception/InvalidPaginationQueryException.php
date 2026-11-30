<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;

/**
 * Rejects invalid query shape, parameters, sort input, Keyset registration
 * or an ineligible Keyset connection before the relevant read proceeds. The
 * page read attempt also uses it for an ineligible PDO object, or an observed
 * session state its policy refuses, before any transaction control.
 */
final class InvalidPaginationQueryException extends SystemMaatifyException implements PhpPersistenceExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::MAATIFY_ERROR;
    }
}
