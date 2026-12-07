<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;

/**
 * Reports a lifecycle misuse detected by the package, in two capabilities:
 *
 * - PdoOneShotTransactionAttempt: a repeated or reentrant call, and an explicit
 *   serialization or restoration of a live attempt, which are deliberately refused.
 * - PdoSafeMatchedMutationAttempt created by withLifecycleFailures() or
 *   withGuardedNonStrict(): a repeated or reentrant call of either entry point only.
 *   That class rejects neither clone nor serialization and promises no format.
 * - PdoBoundMatchedMutationAttempt (one-shot): a repeated or reentrant call, and an
 *   attempt no owner issued. PdoMatchedMutationOwner (reusable, it issues many
 *   attempts): an owner no factory created. Both refuse an explicit serialization or
 *   restoration. A lost handoff is not a lifecycle misuse and uses
 *   TransactionExecutionException.
 *
 * The refusal happens before any I/O and never replaces an earlier receipt. It
 * is a programming error of the caller, not a database failure and not a
 * business validation conflict. It is never used for a genuine external
 * Throwable, which always escapes unchanged, including an external object of
 * this same type: provenance is the origin of the throw, not the caught type.
 */
final class TransactionLifecycleException extends SystemMaatifyException implements PhpPersistenceExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::MAATIFY_ERROR;
    }
}
