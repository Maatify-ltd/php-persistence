<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use Fiber;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt;

/** Typed state shared between a test and the closures of its suspended child lifecycle. Test-only. */
final class PendingChildHolder
{
    /** @var Fiber<mixed, mixed, mixed, mixed>|null */
    public ?Fiber $fiber = null;

    public ?PdoBoundMatchedMutationAttempt $child = null;

    public ?bool $inside = null;

    public ?bool $earlierReturned = null;

    public ?PdoBoundMatchedMutationAttempt $earlier = null;
}
