<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tooling;

/** The production binding until a Decision Record declares a working mechanism: nothing is proven. */
final class ReleaseUndeclaredAuthority implements ReleaseReviewAuthority
{
    public function authenticates(string $recordBytes): bool
    {
        return false;
    }

    public function holdsAuthority(string $reviewer, string $package, string $target): bool
    {
        return false;
    }

    public function isIndependent(string $reviewer, string $sha, string $target): bool
    {
        return false;
    }
}
