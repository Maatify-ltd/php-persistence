<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Enum;

/**
 * Where the first Throwable of one bound matched mutation was proven to originate. Added in 1.2.0, absent from 1.1.0.
 *
 * It is evidence about origin, never authority: it does not grant retry, reuse or recovery.
 */
enum MatchedMutationFailureSourceEnum: string
{
    /** The library itself detected the condition and created the Throwable (validation, eligibility, authority, confirmation, handoff). */
    case LibraryDetected = 'LIBRARY_DETECTED';

    /** An actual PDO or statement call returned false and the library created the Throwable for that returned failure. */
    case DriverReturnedFailure = 'DRIVER_RETURNED_FAILURE';

    /** An external PDO or statement call threw this exact Throwable. It is never reclassified by its type. */
    case ExternalCallThrew = 'EXTERNAL_CALL_THREW';

    /** The origin of the first Throwable could not be proven. */
    case Unattributed = 'UNATTRIBUTED';
}
