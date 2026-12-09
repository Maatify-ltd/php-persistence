<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;

/**
 * Reports a non-throwing PDO transaction-control failure, including the
 * required rollback for a raw Ordering move. Also reports an unconfirmed
 * owned Ordering rollback or a caller transaction that has ended at an
 * operation boundary that requires it to remain active. The transaction
 * attempt also uses it when it cannot confirm a session, savepoint,
 * transaction state or control operation, and when runWithDecision()
 * receives a value that is not a TransactionDecisionCommand.
 *
 * The bound matched identity capability also uses it when a library proof or handoff
 * fails: an attempt whose end is not the one its context requires (a confirmed idle
 * connection for Owned, a confirmed active Host transaction for a child), whose
 * enclosing resource scope has no verified session or no longer qualifies, or whose
 * own lease could not be handed back; a root whose admission probe, transaction
 * control or terminal handoff could not be confirmed, or whose authority was lost; a
 * resource scope that could not take or hand back its authority, or whose admission,
 * hostWork boundary or handback proof could not be confirmed. A root or scope whose
 * callback returned after a stop with no live recorded cause escapes a library
 * instance of this type as its fallback. An external Throwable is never replaced by
 * it, even when it has this same type.
 */
final class TransactionExecutionException extends SystemMaatifyException implements PhpPersistenceExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::MAATIFY_ERROR;
    }
}
