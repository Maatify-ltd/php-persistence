<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Enum;

/** The last connection state this attempt observed. It is never authority to reuse the connection. */
enum PageReadConnectionObservationEnum: string
{
    /** The attempt did not observe the connection state. */
    case NotObserved = 'NOT_OBSERVED';

    /** The same session was observed without an active transaction. */
    case IdleObserved = 'IDLE_OBSERVED';

    /** The same session was observed with an active transaction. */
    case ActiveObserved = 'ACTIVE_OBSERVED';

    /** The session or its transaction state could not be confirmed. */
    case Unconfirmed = 'UNCONFIRMED';
}
