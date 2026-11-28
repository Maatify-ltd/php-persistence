<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Enum;

/** Explicit authority for one matched mutation. */
enum MatchedMutationOwnershipEnum: string
{
    /** Start and settle a transaction on an eligible idle connection. */
    case Owned = 'OWNED';

    /** Use a local savepoint inside the explicit transaction the Host already owns. */
    case JoinHost = 'JOIN_HOST';
}
