<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Enum;

/** Best confirmed evidence about the effect of one matched mutation. */
enum MatchedMutationOperationOutcomeEnum: string
{
    /** No operation window was confirmed. */
    case NotRun = 'NOT_RUN';

    /** A successful locking read found no matching key. */
    case NoMatch = 'NO_MATCH';

    /** The operation window started but no UPDATE was dispatched. */
    case NoWrite = 'NO_WRITE';

    /** The accepted UPDATE remains subject to the Host transaction. */
    case PendingHost = 'PENDING_HOST';

    /** COMMIT for the owned UPDATE was acknowledged. */
    case Committed = 'COMMITTED';

    /** The owned transaction rollback was acknowledged after dispatching UPDATE. */
    case RolledBack = 'ROLLED_BACK';

    /** ROLLBACK TO acknowledged local undo after dispatching UPDATE. */
    case LocalUndone = 'LOCAL_UNDONE';

    /** The effect of a dispatched UPDATE cannot be confirmed. */
    case Unknown = 'UNKNOWN';
}
