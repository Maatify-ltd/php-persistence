<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Tooling\ReleaseObligationFailure;

require_once __DIR__ . '/Tooling/autoload.php';

/**
 * Release Artifact Verification logic that is independent of Git, Composer and the file system layout: the
 * mechanical `A` presentation checks (CI Workflow Standard §2.5), and the checks that bind a recorded Lead
 * acceptance to the exact candidate. The Lead's semantic verdicts live in the GitHub record; this code never
 * performs, authenticates or replaces that review. It only proves the mechanical components and that the
 * evidence it consumes names exactly this package, target, SHA, tree, archives and qualification state.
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

/** The release-facing documents that the Lead reads in full from the raw archive bytes. */
const RELEASE_REVIEW_FILES = [
    'README.md',
    'CHANGELOG.md',
    'SECURITY.md',
    'PHP_PERSISTENCE_PACKAGE_REFERENCE.md',
    'CONTRIBUTING.md',
    'llms.txt',
    'docs/guides/USAGE_GUIDE.md',
    'docs/guides/CONSUMER_VERIFICATION.md',
    'docs/guides/RELEASE_ARTIFACT_VERIFICATION.md',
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
 * The carrier line of the CHANGELOG: the first release heading after `## [Unreleased]`, or the first release
 * heading when there is none. Only this declared position is checked.
 */
function releaseChangelogCarrier(string $changelog): ?string
{
    $afterUnreleased = !str_contains("\n" . $changelog, "\n## [Unreleased]");
    foreach (explode("\n", $changelog) as $line) {
        if ($line === '## [Unreleased]') {
            $afterUnreleased = true;
        } elseif ($afterUnreleased && str_starts_with($line, '## [')) {
            return $line;
        }
    }

    return null;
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
    $statuses['RP-CL-STRUCT'] = releaseChangelogCarrier($read('CHANGELOG.md')) === '## [' . $target . ']'
        ? ['status' => 'PASS', 'reason' => '']
        : ['status' => 'FAIL', 'reason' => 'the CHANGELOG carrier line is missing, dated or misplaced'];

    return $statuses;
}

/**
 * Recursively sorts object keys so that two states compare by meaning, not by key order.
 *
 * @param array<array-key, mixed> $value
 * @return array<array-key, mixed>
 */
function releaseNormalize(array $value): array
{
    foreach ($value as $key => $item) {
        if (is_array($item)) {
            $value[$key] = releaseNormalize($item);
        }
    }
    if (!array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

/**
 * @param list<string> $reasons
 * @return array{status: 'NOT QUALIFIED', reasons: list<string>, recordRef: null, recordSha256: null}
 */
function releaseNotQualified(array $reasons): array
{
    return ['status' => 'NOT QUALIFIED', 'reasons' => $reasons, 'recordRef' => null, 'recordSha256' => null];
}

/**
 * Binds the recorded Lead acceptance that the caller supplies to the exact candidate. Exactly one entry must
 * claim this package, target and SHA: none, several, or one that cannot be read is ambiguity and prevents
 * qualification. The claimed entry must name the tree, the raw hash of each review file in both archives, the
 * qualification state that was established independently, a reference to the Lead's record and that record's hash,
 * and every semantic verdict. A FAIL verdict keeps the result NOT QUALIFIED and is never replaced by another
 * entry. This is not a review and not an authentication: the verdicts are the Lead's, and the result only
 * says that the evidence consumed is complete and names this candidate.
 *
 * @param array{package: string, target: string, sha: string, tree: string, files: list<array{path: string, gitSha256: string, composerSha256: string}>, state: array<array-key, mixed>|null} $context
 * @param list<string> $entries The raw JSON of every acceptance entry supplied.
 * @return array{status: 'PASS'|'NOT QUALIFIED', reasons: list<string>, recordRef: ?string, recordSha256: ?string}
 */
function releaseAssessAcceptance(array $context, array $entries): array
{
    $claimed = [];
    $reasons = [];
    foreach ($entries as $index => $raw) {
        try {
            $entry = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $entry = null;
        }
        if (!is_array($entry) || array_is_list($entry)) {
            $reasons[] = 'entry ' . ($index + 1) . ' cannot be read, so it is ambiguous';

            continue;
        }
        // An entry for another package, target or SHA belongs to another attempt and is not counted.
        if (($entry['package'] ?? null) === $context['package'] && ($entry['target'] ?? null) === $context['target'] && ($entry['sha'] ?? null) === $context['sha']) {
            $claimed[] = $entry;
        }
    }
    if (count($claimed) !== 1 || $reasons !== []) {
        $reasons[] = count($claimed) === 0 ? 'no entry claims this SHA and target' : (count($claimed) > 1 ? 'more than one entry claims this SHA and target' : 'an unreadable entry makes the set ambiguous');

        return releaseNotQualified($reasons);
    }

    $entry = $claimed[0];
    if (($entry['tree'] ?? null) !== $context['tree']) {
        $reasons[] = 'the tree does not match the candidate';
    }
    $expected = [];
    foreach ($context['files'] as $file) {
        $expected[$file['path']] = $file;
    }
    $given = [];
    foreach (is_array($entry['files'] ?? null) ? $entry['files'] : [] as $file) {
        if (is_array($file) && is_string($file['path'] ?? null)) {
            $given[$file['path']] = $file;
        }
    }
    ksort($expected);
    ksort($given);
    if (array_keys($given) !== array_keys($expected)) {
        $reasons[] = 'the entry does not cover exactly the files that review reads in full';
    } else {
        foreach ($expected as $path => $file) {
            if (($given[$path]['gitSha256'] ?? null) !== $file['gitSha256'] || ($given[$path]['composerSha256'] ?? null) !== $file['composerSha256']) {
                $reasons[] = "an archive hash differs for $path";
            }
        }
    }
    if ($context['state'] === null) {
        $reasons[] = 'no independently established qualification state was supplied';
    } elseif (!is_array($entry['qualificationState'] ?? null) || releaseNormalize($entry['qualificationState']) !== releaseNormalize($context['state'])) {
        $reasons[] = 'the qualification state differs from the independently established state';
    }
    $reference = $entry['recordRef'] ?? null;
    $hash = $entry['recordSha256'] ?? null;
    if (!is_string($reference) || trim($reference) === '') {
        $reasons[] = 'the reference to the Lead acceptance record is missing';
    }
    if (!is_string($hash) || preg_match('/\A[0-9a-f]{64}\z/D', $hash) !== 1) {
        $reasons[] = 'the hash of the Lead acceptance record is missing or malformed';
    }

    $verdicts = is_array($entry['verdicts'] ?? null) ? $entry['verdicts'] : [];
    $required = releaseSemanticIdentifiers();
    sort($required);
    $names = array_keys($verdicts);
    sort($names);
    if ($names !== $required) {
        $reasons[] = 'the entry does not carry exactly one verdict for each semantic obligation';
    }
    foreach ($required as $identifier) {
        $verdict = is_array($verdicts[$identifier] ?? null) ? $verdicts[$identifier] : [];
        if (!in_array($verdict['verdict'] ?? null, ['PASS', 'FAIL'], true) || !is_string($verdict['location'] ?? null) || trim($verdict['location']) === ''
            || !is_string($verdict['reason'] ?? null) || trim($verdict['reason']) === ''
        ) {
            $reasons[] = "the verdict for $identifier is missing a verdict, location or reason";
        } elseif ($verdict['verdict'] === 'FAIL') {
            $reasons[] = "the semantic verdict for $identifier is FAIL";
        }
    }
    if ($reasons !== [] || !is_string($reference) || !is_string($hash)) {
        return releaseNotQualified($reasons);
    }

    return ['status' => 'PASS', 'reasons' => [], 'recordRef' => $reference, 'recordSha256' => $hash];
}

/**
 * The gate result of §2.5.1. A failed, missing or unevaluated mechanical component is FAIL and cannot be overridden
 * by a semantic verdict. Only with every mechanical component passing does the acceptance decide.
 *
 * @param array<string, array{status: string, reason: string}> $mechanical
 * @param array{status: 'PASS'|'NOT QUALIFIED', reasons: list<string>, recordRef: ?string, recordSha256: ?string} $semantic
 * @return 'FAIL'|'NOT QUALIFIED'|'RAV PASS'
 */
function releaseDecide(array $mechanical, array $semantic): string
{
    foreach (releaseMechanicalIdentifiers() as $identifier) {
        if (($mechanical[$identifier]['status'] ?? null) !== 'PASS') {
            return 'FAIL';
        }
    }

    return $semantic['status'] === 'PASS' ? 'RAV PASS' : 'NOT QUALIFIED';
}
