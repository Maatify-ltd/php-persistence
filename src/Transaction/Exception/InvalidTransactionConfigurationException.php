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
 *
 * The bound matched identity capability uses it for known admission and authority
 * prerequisites: an owner registration on a connection that is already claimed,
 * retired or registered; a connection of the owner that no longer exists; a foreign
 * PDO; an explicit ownership that the context refuses (JoinHost standalone, Owned
 * inside a root); a raw active Host transaction found by a standalone attempt's
 * admission reads; a root or Basic scope on a claimed, leased, retired, stopped or
 * unqualified connection; a subordinate scope or hostWork on a stopped or retired
 * resource. These are decided before the resource is qualified. Losing a resource that was already qualified (a
 * contradicted session or state, or a failed eligibility predicate under its frame)
 * is not a configuration refusal: it stops that resource and is reported as a
 * transaction or matched execution failure.
 */
final class InvalidTransactionConfigurationException extends SystemMaatifyException implements PhpPersistenceExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::MAATIFY_ERROR;
    }
}
