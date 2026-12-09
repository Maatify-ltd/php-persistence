<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

/** One shared, mutable call counter for nested test closures. Test-only. */
final class CompositeCallCounter
{
    public int $calls = 0;

    /** @var list<string> */
    public array $events = [];
}
