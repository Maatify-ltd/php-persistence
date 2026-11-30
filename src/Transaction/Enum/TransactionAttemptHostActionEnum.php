<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Enum;

/** The recovery this attempt requires from the Host. The Host still owns connection policy. */
enum TransactionAttemptHostActionEnum: string
{
    /** This attempt requires no additional recovery. */
    case None = 'NONE';

    /** The same session was observed after the failure, and the Host must resolve its own transaction scope before any further SQL. */
    case ResolveHostScope = 'RESOLVE_HOST_SCOPE';

    /** Send no further SQL on the connection; reconcile or retire it. */
    case StopAndReconcileConnection = 'STOP_AND_RECONCILE_CONNECTION';
}
