<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Enum;

/** Who managed the transaction scope of this page read attempt. */
enum PageReadScopeEnum: string
{
    /** The attempt was refused or failed before it chose a scope. */
    case NotAdmitted = 'NOT_ADMITTED';

    /** The attempt owned one read-only REPEATABLE READ transaction. */
    case Owned = 'OWNED';

    /** The page was read in the Host-managed transaction state without transaction control. */
    case HostManaged = 'HOST_MANAGED';
}
