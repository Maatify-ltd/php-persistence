<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Enum;

/** Evidence about the whole transaction this attempt ran in. */
enum TransactionAttemptTransactionOutcomeEnum: string
{
    /** No transaction was started or joined. */
    case NotStarted = 'NOT_STARTED';

    /** The Host transaction was confirmed active and remains for the Host to end. */
    case NotOwnedPending = 'NOT_OWNED_PENDING';

    /** The owned transaction was committed and the end acknowledged. */
    case Committed = 'COMMITTED';

    /** The owned transaction was rolled back and the end acknowledged. */
    case RolledBack = 'ROLLED_BACK';

    /** The same session was confirmed without the transaction this attempt ran in. How it ended is unknown, and so is whether earlier Host work survived. */
    case Lost = 'LOST';

    /** The transaction may exist or have changed and its state could not be established. */
    case Unknown = 'UNKNOWN';
}
