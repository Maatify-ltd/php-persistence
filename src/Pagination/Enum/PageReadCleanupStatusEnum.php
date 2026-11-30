<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Enum;

/** Whether the cleanup required by a failure was evidenced. */
enum PageReadCleanupStatusEnum: string
{
    /** No cursor release or owned transaction end was owed by this attempt. */
    case NotNeeded = 'NOT_NEEDED';

    /** Every owed cursor release, and any owed owned end, was acknowledged and confirmed. */
    case Confirmed = 'CONFIRMED';

    /**
     * Owed cleanup failed, could not be attempted, or could not be authorized,
     * for example an owned transaction whose START or end was not acknowledged.
     */
    case Unconfirmed = 'UNCONFIRMED';
}
