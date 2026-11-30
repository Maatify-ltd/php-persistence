<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Enum;

/** The consistency evidence for a returned page. */
enum PageReadConsistencyEnum: string
{
    /** No page was returned with a consistency guarantee. */
    case NotEstablished = 'NOT_ESTABLISHED';

    /** Total, filtered count and data came from one confirmed owned read view. */
    case SingleSnapshot = 'SINGLE_SNAPSHOT';

    /** The page completed in the Host-managed state. Its consistency is whatever the Host transaction provides. */
    case HostDefined = 'HOST_DEFINED';
}
