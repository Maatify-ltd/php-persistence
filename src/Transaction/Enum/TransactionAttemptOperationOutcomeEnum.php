<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Enum;

/** Evidence about the effect of the callback work, independently of the whole transaction. */
enum TransactionAttemptOperationOutcomeEnum: string
{
    /** The callback was not invoked. */
    case NotRun = 'NOT_RUN';

    /** The callback work was kept inside the Host transaction; the Host owns its final outcome. */
    case PendingHost = 'PENDING_HOST';

    /** The owned transaction holding the callback work was committed and acknowledged. */
    case Committed = 'COMMITTED';

    /** The owned transaction holding the callback work was rolled back and acknowledged. */
    case RolledBack = 'ROLLED_BACK';

    /** The callback work was undone to the operation savepoint and acknowledged. It says nothing about the later fate of the Host transaction or of earlier Host work. */
    case LocalUndone = 'LOCAL_UNDONE';

    /** The callback ran and its final effect could not be established. */
    case Unknown = 'UNKNOWN';
}
