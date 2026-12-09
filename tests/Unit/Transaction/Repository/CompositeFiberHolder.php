<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Fiber;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionLease;

/** Typed state shared between a composite lifecycle test and its suspended work. Test-only. */
final class CompositeFiberHolder
{
    /** @var Fiber<mixed, mixed, mixed, mixed>|null */
    public ?Fiber $fiber = null;

    public ?TransactionConnectionLease $lease = null;
}
