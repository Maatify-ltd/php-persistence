<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Enum;

/** The stage at which a transaction attempt failed or its cleanup stopped. */
enum TransactionAttemptFailureStageEnum: string
{
    /** Local eligibility of the PDO object. */
    case Admission = 'ADMISSION';

    /** Session identity, server autocommit and the transaction state before any control. */
    case Preflight = 'PREFLIGHT';

    /** START TRANSACTION READ WRITE for the owned transaction. */
    case Begin = 'BEGIN';

    /** Confirmation of the same session with an active transaction before the callback. */
    case ConfirmStart = 'CONFIRM_START';

    /** The owned witness savepoint or the Host operation savepoint. */
    case OpenSavepoint = 'OPEN_SAVEPOINT';

    /** The Host callback. */
    case Callback = 'CALLBACK';

    /** Validation of the decision command returned by the callback. */
    case Decision = 'DECISION';

    /** Confirmation of the same active session before the owned witness release and end, including before the owned rollback after a failure. */
    case ConfirmBeforeEnd = 'CONFIRM_BEFORE_END';

    /** Release of the owned witness savepoint before the explicit end. */
    case WitnessRelease = 'WITNESS_RELEASE';

    /** COMMIT AND NO CHAIN NO RELEASE. */
    case Commit = 'COMMIT';

    /** ROLLBACK AND NO CHAIN NO RELEASE. */
    case Rollback = 'ROLLBACK';

    /** ROLLBACK TO SAVEPOINT of the Host operation savepoint. */
    case RollbackToSavepoint = 'ROLLBACK_TO_SAVEPOINT';

    /** RELEASE SAVEPOINT of the Host operation savepoint. */
    case ReleaseSavepoint = 'RELEASE_SAVEPOINT';

    /** Confirmation of the same session after the owned end or the savepoint settlement. */
    case ConfirmAfterEnd = 'CONFIRM_AFTER_END';

    /** The attempt stopped without reaching a recorded terminal stage. */
    case Lifecycle = 'LIFECYCLE';
}
