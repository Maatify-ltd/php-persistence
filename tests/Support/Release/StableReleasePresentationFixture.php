<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Support\Release;

/**
 * The single test-owned source of the qualification state that the release verification specimens simulate: a
 * new Stable target `1.1.0` while the support line `1.x` already exists from the published `1.0.0`.
 */
final class StableReleasePresentationFixture
{
    public const string TARGET = '1.1.0';

    public const array DOCUMENTS = [
        'README.md' => <<<'MARKDOWN'
            # PHP Persistence

            This release artifact targets Stable `1.1.0`.

            The following command resolves after this exact version is published on Packagist.

            ```sh
            composer require maatify/php-persistence:1.1.0
            ```
            MARKDOWN,
        'CHANGELOG.md' => <<<'MARKDOWN'
            # Changelog

            ## [Unreleased]

            ## [1.1.0]

            - Release change.

            ## [1.0.0] - 2026-07-01

            First Stable release.
            MARKDOWN,
        'SECURITY.md' => <<<'MARKDOWN'
            # Security Policy

            This security policy accompanies the Stable target `1.1.0`.

            The support line `1.x` is supported by the published Stable release `1.0.0`.
            MARKDOWN,
    ];

    /** The independently established qualification state of that target: what is published and supported. */
    public const array STATE = [
        'lifecycle' => 'release-target',
        'publishedVersions' => [['version' => '1.0.0', 'evidence' => 'packagist-and-github-release']],
        'supportedLines' => [['line' => '1.x', 'evidence' => 'published-support-policy']],
    ];
}
