<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Enum;

/** The recovery this attempt requires from the Host. The Host still owns connection policy. */
enum PageReadHostActionEnum: string
{
    /** This attempt requires no additional recovery. */
    case None = 'NONE';

    /**
     * The same session was observed after the failure with its cursor released,
     * and the Host must resolve its own transaction scope before continuing.
     */
    case ResolveHostScope = 'RESOLVE_HOST_SCOPE';

    /** Stop using the connection and reconcile or retire it before any reuse. */
    case StopAndReconcileConnection = 'STOP_AND_RECONCILE_CONNECTION';
}
