<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Enum;

/** Whole-transaction evidence at the end of the attempt. */
enum MatchedMutationTransactionOutcomeEnum: string
{
    /** No transaction clearance was issued. */
    case NotObserved = 'NOT_OBSERVED';

    /** The same Host transaction was confirmed active. */
    case HostActive = 'HOST_ACTIVE';

    /** The admitted Host transaction is no longer active on the same session. */
    case HostLost = 'HOST_LOST';

    /** The owned COMMIT was acknowledged. */
    case Committed = 'COMMITTED';

    /** The owned ROLLBACK was acknowledged. */
    case RolledBack = 'ROLLED_BACK';

    /** The transaction outcome could not be confirmed. */
    case Unknown = 'UNKNOWN';
}
