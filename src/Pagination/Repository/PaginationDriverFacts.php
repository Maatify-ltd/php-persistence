<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Repository;

/**
 * @internal Keeps the driver error facts of the most recent holder call only
 * when that call reported failure by return value. Every holder call clears
 * it first, so a later mapper or validation failure never inherits an earlier
 * diagnostic. Facts are read from the failing object at the call boundary.
 * Only the page read attempt enables capture; other engine callers keep their
 * existing driver call sequence unchanged.
 */
final class PaginationDriverFacts
{
    /** @var array{?string, ?int} */
    private array $facts = [null, null];

    public function __construct(private readonly bool $enabled = false) {}

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function clear(): void
    {
        $this->facts = [null, null];
    }

    /** @param array<mixed> $errorInfo The errorInfo() of the object whose call returned failure. */
    public function capture(array $errorInfo): void
    {
        $state = $errorInfo[0] ?? null;
        $code = $errorInfo[1] ?? null;
        $this->facts = [is_string($state) ? $state : null, is_int($code) ? $code : null];
    }

    /** @return array{?string, ?int} */
    public function current(): array
    {
        return $this->facts;
    }
}
