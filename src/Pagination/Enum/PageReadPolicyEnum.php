<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Enum;

/** Selects whether a page read may run inside a Host-managed transaction. */
enum PageReadPolicyEnum: string
{
    /** Only an owned single-snapshot read is admitted. The default. */
    case SnapshotRequired = 'SNAPSHOT_REQUIRED';

    /** An owned single-snapshot read, or a read inside the Host-managed transaction without transaction control. */
    case SnapshotOrHostTransaction = 'SNAPSHOT_OR_HOST_TRANSACTION';
}
