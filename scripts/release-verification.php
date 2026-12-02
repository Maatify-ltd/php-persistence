<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Tooling\ReleaseObligationFailure;

require_once __DIR__ . '/Tooling/autoload.php';

/**
 * Release Artifact Verification logic that is independent of Git, Composer and the file system layout: the
 * mechanical `A` presentation checks (CI Workflow Standard §2.5). The semantic review is the Lead's direct work and
 * is recorded on the release thread together with the final RAV result for the exact SHA and the evidence this code
 * produces. Nothing here reads, authenticates or replaces that record.
 */

/** The minimum proof mode of every release presentation obligation, taken from the Standard. */
const RELEASE_REQUIRED_MODES = [
    'RP-MANIFEST' => 'A',
    'RP-FILES' => 'A',
    'RP-DIST' => 'A',
    'RP-CL-STRUCT' => 'A',
    'RP-ID-TARGET' => 'A+B',
    'RP-INSTALL' => 'A+B',
    'RP-SEC-LIFECYCLE' => 'A+B',
    'RP-NO-FALSE-PUB' => 'B',
    'RP-TIME-SCOPE' => 'B',
    'RP-CL-SEMANTIC' => 'B',
];

/**
 * @return list<'A'|'B'>
 */
function releaseModeComponents(string $mode): array
{
    return match ($mode) {
        'A' => ['A'],
        'B' => ['B'],
        default => ['A', 'B'],
    };
}

/** @return list<string> Identifiers whose required mode includes the semantic component. */
function releaseSemanticIdentifiers(): array
{
    return array_keys(array_filter(RELEASE_REQUIRED_MODES, static fn(string $mode): bool => in_array('B', releaseModeComponents($mode), true)));
}

/** @return list<string> Identifiers whose required mode includes the mechanical component. */
function releaseMechanicalIdentifiers(): array
{
    return array_keys(array_filter(RELEASE_REQUIRED_MODES, static fn(string $mode): bool => in_array('A', releaseModeComponents($mode), true)));
}

/**
 * The literal lines that the mechanical components require, derived from the exact target. Each must appear once,
 * as a whole line and byte for byte. Everything else in these files is judged by the semantic review.
 *
 * @return list<array{obligation: string, file: string, line: string}>
 */
function releaseCarriers(string $target): array
{
    return [
        ['obligation' => 'RP-ID-TARGET', 'file' => 'README.md', 'line' => 'This release artifact targets Stable `' . $target . '`.'],
        ['obligation' => 'RP-INSTALL', 'file' => 'README.md', 'line' => 'The following command resolves after this exact version is published on Packagist.'],
        ['obligation' => 'RP-INSTALL', 'file' => 'README.md', 'line' => 'composer require maatify/php-persistence:' . $target],
        ['obligation' => 'RP-SEC-LIFECYCLE', 'file' => 'SECURITY.md', 'line' => 'This security policy accompanies the Stable target `' . $target . '`.'],
    ];
}

/**
 * The lines of the CHANGELOG that are outside fenced code blocks. A fence opens with three or more backticks or
 * tildes and closes with at least as many of the same character on a line of its own; anything else inside it,
 * including the other fence character, is part of the example. Both structural checks read these lines, so an
 * example is never counted as a section. This is the only structure the checks understand.
 *
 * @return list<string>
 */
function releaseChangelogLines(string $changelog): array
{
    $lines = [];
    $fence = null;
    foreach (explode("\n", $changelog) as $line) {
        if ($fence === null) {
            if (preg_match('/^[ \t]{0,3}(`{3,}|~{3,})/', $line, $open) === 1) {
                $fence = $open[1];

                continue;
            }
            $lines[] = $line;
        } elseif (preg_match('/^[ \t]{0,3}(`{3,}|~{3,})[ \t]*$/', $line, $close) === 1 && $close[1][0] === $fence[0] && strlen($close[1]) >= strlen($fence)) {
            $fence = null;
        }
    }

    return $lines;
}

/**
 * The carrier line of the CHANGELOG: the first release heading after `## [Unreleased]`, or the first release
 * heading when there is none, among the lines outside fenced code. Uniqueness is checked separately on the same lines.
 */
function releaseChangelogCarrier(string $changelog): ?string
{
    $lines = releaseChangelogLines($changelog);
    $afterUnreleased = !in_array('## [Unreleased]', $lines, true);
    foreach ($lines as $line) {
        if ($line === '## [Unreleased]') {
            $afterUnreleased = true;
        } elseif ($afterUnreleased && str_starts_with($line, '## [')) {
            return $line;
        }
    }

    return null;
}

/** How many times the exact undated heading of the target appears as a whole line outside fenced code. */
function releaseChangelogTargetCount(string $changelog, string $target): int
{
    return count(array_keys(releaseChangelogLines($changelog), '## [' . $target . ']', true));
}

/**
 * Applies the mechanical `A` components that read the presentation documents of one archive directory. It never
 * reads a semantic verdict and a pass here is not a statement about meaning.
 *
 * @param callable(string): string $read Reads a file of the archive directory by its relative path.
 * @return array<string, array{status: string, reason: string}>
 */
function releaseAssessPresentation(string $target, callable $read): array
{
    $statuses = [];
    foreach (['RP-ID-TARGET', 'RP-INSTALL', 'RP-SEC-LIFECYCLE'] as $identifier) {
        $statuses[$identifier] = ['status' => 'PASS', 'reason' => ''];
    }
    foreach (releaseCarriers($target) as $carrier) {
        $count = count(array_keys(explode("\n", $read($carrier['file'])), $carrier['line'], true));
        if ($count !== 1 && $statuses[$carrier['obligation']]['status'] === 'PASS') {
            $statuses[$carrier['obligation']] = ['status' => 'FAIL', 'reason' => sprintf('a required line appears %d times in %s, not exactly once', $count, $carrier['file'])];
        }
    }
    $changelog = $read('CHANGELOG.md');
    $statuses['RP-CL-STRUCT'] = releaseChangelogCarrier($changelog) !== '## [' . $target . ']'
        ? ['status' => 'FAIL', 'reason' => 'the CHANGELOG carrier line is missing, dated or misplaced']
        : (releaseChangelogTargetCount($changelog, $target) !== 1
            ? ['status' => 'FAIL', 'reason' => 'the exact undated target section is not unique in the CHANGELOG']
            : ['status' => 'PASS', 'reason' => '']);

    return $statuses;
}

/**
 * Whether every mechanical component passed. A failed, missing or unevaluated component fails the gate, and no
 * semantic verdict can change that. A pass is not a statement about meaning: the final RAV result also needs the
 * Lead's recorded acceptance of the semantic components for this exact SHA and target.
 *
 * @param array<string, array{status: string, reason: string}> $mechanical
 */
function releaseMechanicalPasses(array $mechanical): bool
{
    foreach (releaseMechanicalIdentifiers() as $identifier) {
        if (($mechanical[$identifier]['status'] ?? null) !== 'PASS') {
            return false;
        }
    }

    return true;
}
