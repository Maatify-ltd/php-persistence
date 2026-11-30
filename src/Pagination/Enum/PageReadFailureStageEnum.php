<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Enum;

/** The stage at which a page read attempt failed or its cleanup stopped. */
enum PageReadFailureStageEnum: string
{
    /** Local eligibility of the PDO object. */
    case Admission = 'ADMISSION';

    /** Session identity, server autocommit and the transaction state before any control. */
    case Preflight = 'PREFLIGHT';

    /** SET TRANSACTION ISOLATION LEVEL REPEATABLE READ for the next transaction. */
    case SetIsolation = 'SET_ISOLATION';

    /** START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY. */
    case Start = 'START';

    /** Confirmation of the same session with an active transaction after START. */
    case ConfirmStart = 'CONFIRM_START';

    /** Counts, data rows, the mapper, and the Host-managed same-session observation. */
    case Read = 'READ';

    /** A tracked cursor release that failed, wherever it occurred, or the cleanup release after a failure. */
    case CursorRelease = 'CURSOR_RELEASE';

    /** Confirmation of the same active session before the explicit end. */
    case ConfirmBeforeEnd = 'CONFIRM_BEFORE_END';

    /** COMMIT AND NO CHAIN NO RELEASE. */
    case Commit = 'COMMIT';

    /** ROLLBACK AND NO CHAIN NO RELEASE. */
    case Rollback = 'ROLLBACK';

    /** Confirmation of the same idle session after the explicit end. */
    case ConfirmAfterEnd = 'CONFIRM_AFTER_END';

    /** The attempt stopped without reaching a recorded terminal stage. */
    case Lifecycle = 'LIFECYCLE';
}
