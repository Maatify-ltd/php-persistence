<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Enum;

/** Whether the settlement cleanup required by a failure was evidenced. An ordinary discard is not cleanup. */
enum TransactionAttemptCleanupStatusEnum: string
{
    /** No settlement cleanup was owed by this attempt. */
    case NotNeeded = 'NOT_NEEDED';

    /** Every owed rollback or savepoint undo was acknowledged and confirmed. */
    case Confirmed = 'CONFIRMED';

    /** Owed cleanup failed, could not be attempted, or could not be authorized, for example a transaction whose begin or end was not acknowledged. */
    case Unconfirmed = 'UNCONFIRMED';
}
