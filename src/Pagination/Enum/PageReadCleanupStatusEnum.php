<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Enum;

/** Whether the cleanup required by a failure was evidenced. */
enum PageReadCleanupStatusEnum: string
{
    /** No settlement cleanup was required. */
    case NotNeeded = 'NOT_NEEDED';

    /** All required cleanup was acknowledged and confirmed. */
    case Confirmed = 'CONFIRMED';

    /** Required cleanup failed or could not be confirmed. */
    case Unconfirmed = 'UNCONFIRMED';
}
