<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Enum;

/** Evidence about the transaction this attempt owned, if any. */
enum PageReadTransactionOutcomeEnum: string
{
    /** No owned transaction was started by this attempt. */
    case NotStarted = 'NOT_STARTED';

    /** The read ran in the Host-managed state. The Host owns any transaction outcome. */
    case NotOwned = 'NOT_OWNED';

    /** The owned transaction end was acknowledged as COMMIT. */
    case Committed = 'COMMITTED';

    /** The owned transaction end was acknowledged as ROLLBACK. */
    case RolledBack = 'ROLLED_BACK';

    /** An owned transaction may exist or may have ended, but no end was acknowledged. */
    case Unknown = 'UNKNOWN';
}
