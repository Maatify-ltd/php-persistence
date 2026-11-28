<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Support\Release;

/** Supplies synthetic presentation documents for the qualified Stable 1.0.0 archive. */
final class StableReleasePresentationFixture
{
    public const array DOCUMENTS = [
        'README.md' => <<<'MARKDOWN'
            # PHP Persistence

            This release artifact targets Stable `1.0.0`.

            The following command resolves after this exact version is published on Packagist.

            ```sh
            composer require maatify/php-persistence:1.0.0
            ```
            MARKDOWN,
        'CHANGELOG.md' => <<<'MARKDOWN'
            # Changelog

            ## [1.0.0]

            First Stable release.
            MARKDOWN,
        'SECURITY.md' => <<<'MARKDOWN'
            # Security Policy

            This security policy accompanies the Stable target `1.0.0`.

            No Stable support line was established during release preparation.
            MARKDOWN,
    ];
}
