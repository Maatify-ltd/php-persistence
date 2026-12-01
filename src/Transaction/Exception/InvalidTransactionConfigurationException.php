<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;

/**
 * A transaction configuration or Safe Matched Mutation input is ineligible.
 *
 * Covers runner retry limits, invalid mutation plans or assignments, and
 * connection or ownership conditions that prevent a mutation from starting.
 * The transaction attempt also uses it for an ineligible PDO object or an
 * idle session with server autocommit off, before any transaction control.
 */
final class InvalidTransactionConfigurationException extends SystemMaatifyException implements PhpPersistenceExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::MAATIFY_ERROR;
    }
}
