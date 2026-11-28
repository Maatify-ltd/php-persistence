<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Enum;

/** Stage in which the first failure of a matched mutation occurred. */
enum MatchedMutationFailureStageEnum: string
{
    /** Validation or initial eligibility. */
    case Admission = 'ADMISSION';

    /** A same-session or transaction-state probe. */
    case Probe = 'PROBE';

    /** Start of an owned transaction. */
    case Begin = 'BEGIN';

    /** Opening the local Host window. */
    case Savepoint = 'SAVEPOINT';

    /** Reading and releasing the locked key. */
    case Read = 'READ';

    /** Executing, verifying or releasing the bounded UPDATE. */
    case Update = 'UPDATE';

    /** Release of the operation savepoint. */
    case Release = 'RELEASE';

    /** Rolling back to the operation savepoint. */
    case RollbackTo = 'ROLLBACK_TO';

    /** Ending the owned transaction by rollback. */
    case Rollback = 'ROLLBACK';

    /** Ending the owned transaction by commit. */
    case Commit = 'COMMIT';

    /** Verification after transaction control acknowledged. */
    case Confirmation = 'CONFIRMATION';
}
