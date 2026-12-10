<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Enum;

/**
 * Whether this attempt permits continued use of the connection.
 *
 * The disposition is per-attempt evidence in the receipt. It cannot
 * independently authorize reuse of the connection, and it never clears an
 * enclosing resource scope or an owner stop: a Host that holds such a scope
 * stays bound by it whatever a later attempt reports.
 */
enum MatchedMutationDispositionEnum: string
{
    /** No new authority to use the connection was granted. */
    case NoAccess = 'NO_ACCESS';

    /** The same owned connection has been confirmed idle. */
    case IdleConfirmed = 'IDLE_CONFIRMED';

    /** Local settlement and the continuing Host transaction were confirmed. */
    case HostActiveConfirmed = 'HOST_ACTIVE_CONFIRMED';

    /** The Host must stop using all aliases of the connection and retire it. */
    case DiscardRequired = 'DISCARD_REQUIRED';
}
