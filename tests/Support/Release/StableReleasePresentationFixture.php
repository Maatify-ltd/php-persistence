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

    /**
     * A complete profile, declared by the test and not read from the repository, so that the specimens do not depend
     * on live release documentation. Every mutation of a specimen starts from this value.
     *
     * @param list<array{obligation: string, file: string, kind: string, text: string, historical?: bool}> $extraLiterals Literals declared in addition to the base ones.
     * @param string|null $without An obligation whose literals are left out, leaving it without a declared carrier.
     * @return array<string, mixed>
     */
    public static function profile(array $extraLiterals = [], ?string $without = null): array
    {
        $modes = [
            'RP-MANIFEST' => 'A',
            'RP-FILES' => 'A',
            'RP-DIST' => 'A',
            'RP-ID-TARGET' => 'A+B',
            'RP-INSTALL' => 'A+B',
            'RP-NO-FALSE-PUB' => 'B',
            'RP-TIME-SCOPE' => 'B',
            'RP-CL-STRUCT' => 'A',
            'RP-CL-SEMANTIC' => 'B',
            'RP-SEC-LIFECYCLE' => 'A+B',
        ];
        $obligations = [];
        foreach ($modes as $id => $mode) {
            $obligations[] = ['id' => $id, 'mode' => $mode, 'evidence' => 'Declared by the test.'];
        }

        $literals = [
            ['obligation' => 'RP-ID-TARGET', 'file' => 'README.md', 'kind' => 'line', 'text' => 'This release artifact targets Stable `{target}`.'],
            ['obligation' => 'RP-INSTALL', 'file' => 'README.md', 'kind' => 'line', 'text' => 'The following command resolves after this exact version is published on Packagist.'],
            ['obligation' => 'RP-INSTALL', 'file' => 'README.md', 'kind' => 'line', 'text' => 'composer require maatify/php-persistence:{target}'],
            ['obligation' => 'RP-SEC-LIFECYCLE', 'file' => 'SECURITY.md', 'kind' => 'line', 'text' => 'This security policy accompanies the Stable target `{target}`.'],
            ...$extraLiterals,
        ];

        return [
            'profileVersion' => 1,
            'package' => 'maatify/php-persistence',
            'changelogCarrier' => 'first-release-heading-after-unreleased',
            'obligations' => $obligations,
            'literals' => array_values(array_filter($literals, static fn(array $literal): bool => $literal['obligation'] !== $without)),
            'reviewFiles' => ['README.md', 'CHANGELOG.md', 'SECURITY.md', 'docs/release/verification-profile.json'],
            'localPolicy' => [],
        ];
    }

    public static function profileJson(): string
    {
        return json_encode(self::profile(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
    }
}
