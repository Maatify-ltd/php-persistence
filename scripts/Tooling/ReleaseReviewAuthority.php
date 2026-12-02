<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tooling;

/**
 * Answers the three questions about a Semantic Review Record that no file content can answer. The Decision
 * Record of the package declares the mechanism that implements it.
 */
interface ReleaseReviewAuthority
{
    /** Authenticity and integrity: the exact retrieved record bytes come from the designated reviewer. */
    public function authenticates(string $recordBytes): bool;

    /** Authority: the reviewer holds acceptance authority for this package and target (CI §2.5.6). */
    public function holdsAuthority(string $reviewer, string $package, string $target): bool;

    /** Independence: the reviewer is not an author, co-author or executor of the reviewed change. */
    public function isIndependent(string $reviewer, string $sha, string $target): bool;
}
