<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Enum;

/** Who owned the transaction scope of this transaction attempt. */
enum TransactionAttemptOwnershipEnum: string
{
    /** The attempt was refused or failed before it chose a scope. */
    case NotAdmitted = 'NOT_ADMITTED';

    /** The attempt selected its owned path: it begins, ends and confirms its own transaction. */
    case Owned = 'OWNED';

    /** The attempt ran inside the active Host transaction behind its own savepoint and never ends that transaction. */
    case HostSavepoint = 'HOST_SAVEPOINT';
}
