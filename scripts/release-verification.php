<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Tooling\ReleaseObligationFailure;

require_once __DIR__ . '/Tooling/autoload.php';

/**
 * Release Artifact Verification logic that is independent of Git, Composer and the file system layout:
 * the package verification profile (CI Workflow Standard §2.5.2), the mechanical `A` presentation checks,
 * the Semantic Review Record binding checks (§2.5.5) and the gate decision (§2.5.1).
 *
 * Nothing here authenticates a reviewer: authenticity, authority and independence are not established by any
 * declared mechanism, so a Semantic Review Record is never accepted and the gate cannot reach RAV PASS.
 */

/** The minimum proof mode of every release presentation obligation, taken from the Standard and never from a profile. */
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

/** Where the version-controlled package verification profile lives in the candidate tree. */
const RELEASE_PROFILE_PATH = 'docs/release/verification-profile.json';

const RELEASE_CHANGELOG_CARRIER = 'first-release-heading-after-unreleased';

const RELEASE_REVIEW_METHOD = 'raw-archive-bytes';

/**
 * @return list<'A'|'B'>|null The proof components of a mode, or null for an unknown mode.
 */
function releaseModeComponents(string $mode): ?array
{
    return match ($mode) {
        'A' => ['A'],
        'B' => ['B'],
        'A+B' => ['A', 'B'],
        default => null,
    };
}

/** @return list<string> Identifiers whose required mode includes the semantic component. */
function releaseSemanticIdentifiers(): array
{
    $identifiers = [];
    foreach (RELEASE_REQUIRED_MODES as $identifier => $mode) {
        if (in_array('B', releaseModeComponents($mode) ?? [], true)) {
            $identifiers[] = $identifier;
        }
    }

    return $identifiers;
}

/**
 * Parses and validates a verification profile. A profile declares evidence and carriers; it never certifies
 * a result and never exempts an obligation.
 *
 * @return array{
 *     obligations: array<string, string>,
 *     literals: list<array{obligation: string, file: string, kind: string, text: string, historical: bool}>,
 *     reviewFiles: list<string>
 * }
 *
 * @throws ReleaseObligationFailure When the profile is malformed, incomplete or declares a result or exemption.
 */
function releaseProfileParse(string $json): array
{
    $fail = static fn(string $message): ReleaseObligationFailure => new ReleaseObligationFailure('PROFILE', $message);
    try {
        $profile = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw $fail('The verification profile is not valid JSON');
    }
    if (!is_array($profile) || array_is_list($profile)) {
        throw $fail('The verification profile must be a JSON object');
    }
    $forbidden = ['result', 'results', 'verdict', 'verdicts', 'status', 'passed', 'pass', 'exemption', 'exemptions', 'exempt', 'notapplicable', 'not_applicable'];
    $scan = static function (array $value) use (&$scan, $forbidden): bool {
        foreach ($value as $key => $item) {
            if (is_string($key) && in_array(strtolower($key), $forbidden, true)) {
                return true;
            }
            if (is_array($item) && $scan($item)) {
                return true;
            }
        }

        return false;
    };
    if ($scan($profile)) {
        throw $fail('The verification profile declares a result or an exemption');
    }
    if (($profile['profileVersion'] ?? null) !== 1 || ($profile['changelogCarrier'] ?? null) !== RELEASE_CHANGELOG_CARRIER) {
        throw $fail('Unsupported verification profile version or CHANGELOG carrier');
    }

    $entries = $profile['obligations'] ?? null;
    if (!is_array($entries) || !array_is_list($entries)) {
        throw $fail('The profile must map obligations as a list');
    }
    $obligations = [];
    foreach ($entries as $entry) {
        $identifier = is_array($entry) ? ($entry['id'] ?? null) : null;
        $mode = is_array($entry) ? ($entry['mode'] ?? null) : null;
        $evidence = is_array($entry) ? ($entry['evidence'] ?? null) : null;
        if (!is_string($identifier) || !is_string($mode) || !is_string($evidence) || trim($evidence) === '') {
            throw $fail('Every profile obligation needs an id, a mode and evidence');
        }
        if (!array_key_exists($identifier, RELEASE_REQUIRED_MODES)) {
            throw $fail('The profile names an unknown obligation: ' . $identifier);
        }
        if (array_key_exists($identifier, $obligations)) {
            throw $fail('The profile maps an obligation more than once: ' . $identifier);
        }
        $components = releaseModeComponents($mode);
        if ($components === null) {
            throw $fail('The profile uses an unknown mode for ' . $identifier);
        }
        if ($components !== releaseModeComponents(RELEASE_REQUIRED_MODES[$identifier])) {
            // A raised mode would need a mechanism this verifier does not implement: reject it instead of passing it.
            throw $fail('The profile mode for ' . $identifier . ' is not the Standard\'s minimum mode, which is the only mode this verifier implements');
        }
        $obligations[$identifier] = $mode;
    }
    $missing = array_diff(array_keys(RELEASE_REQUIRED_MODES), array_keys($obligations));
    if ($missing !== []) {
        throw $fail('The profile omits an obligation: ' . implode(', ', $missing));
    }

    $literals = [];
    $declared = $profile['literals'] ?? null;
    if (!is_array($declared) || !array_is_list($declared)) {
        throw $fail('The profile must declare its literals as a list');
    }
    foreach ($declared as $literal) {
        $obligation = is_array($literal) ? ($literal['obligation'] ?? null) : null;
        $file = is_array($literal) ? ($literal['file'] ?? null) : null;
        $kind = is_array($literal) ? ($literal['kind'] ?? null) : null;
        $text = is_array($literal) ? ($literal['text'] ?? null) : null;
        $historical = is_array($literal) ? ($literal['historical'] ?? false) : false;
        if (!is_string($obligation) || !is_string($file) || !in_array($kind, ['block', 'line'], true) || !is_string($text) || $text === ''
            || !is_bool($historical) || !isset($obligations[$obligation]) || !in_array('A', releaseModeComponents($obligations[$obligation]) ?? [], true)
            || preg_match('~\A[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*\z~', $file) !== 1
            || ($historical && str_contains($text, '{target}'))
        ) {
            throw $fail('A declared literal is malformed or belongs to an obligation without a mechanical component');
        }
        $literals[] = ['obligation' => $obligation, 'file' => $file, 'kind' => $kind, 'text' => $text, 'historical' => $historical];
    }

    $reviewFiles = $profile['reviewFiles'] ?? null;
    if (!is_array($reviewFiles) || !array_is_list($reviewFiles)) {
        throw $fail('The profile must list the files that semantic review reads in full');
    }
    $reviewList = [];
    foreach ($reviewFiles as $path) {
        if (!is_string($path) || preg_match('~\A[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*\z~', $path) !== 1) {
            throw $fail('A review file path is malformed');
        }
        $reviewList[] = $path;
    }
    $required = ['README.md', 'CHANGELOG.md', 'SECURITY.md', RELEASE_PROFILE_PATH, ...array_column($literals, 'file')];
    if (array_diff($required, $reviewList) !== [] || count($reviewList) !== count(array_unique($reviewList))) {
        throw $fail('The review file list must name each presentation document, the profile and every literal file exactly once');
    }

    return ['obligations' => $obligations, 'literals' => $literals, 'reviewFiles' => $reviewList];
}

/** Counts a declared literal in a file: a block as an exact substring, a line as an exact whole line. */
function releaseLiteralCount(string $contents, string $kind, string $text): int
{
    if ($kind === 'block') {
        return substr_count($contents, $text);
    }

    return count(array_keys(explode("\n", $contents), $text, true));
}

/**
 * The carrier line of the CHANGELOG: the first release heading after `## [Unreleased]`, or the first release
 * heading when there is none. Only this declared position is checked; every other heading, and whether a heading
 * is a code example, is left to semantic review.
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
 * Applies the mechanical `A` components that read the presentation documents of one archive directory. Returns each obligation's status; it never reads or accepts a semantic verdict.
 *
 * @param array{obligations: array<string, string>, literals: list<array{obligation: string, file: string, kind: string, text: string, historical: bool}>, reviewFiles: list<string>} $profile
 * @param callable(string): string $read Reads a file of the archive directory by its relative path.
 * @return array{a: array<string, array{status: string, reason: string}>}
 */
function releaseAssessPresentation(array $profile, string $target, callable $read): array
{
    $statuses = [];
    foreach (['RP-ID-TARGET', 'RP-INSTALL', 'RP-SEC-LIFECYCLE'] as $identifier) {
        $statuses[$identifier] = ['status' => 'PASS', 'reason' => ''];
    }
    $declaredFor = array_count_values(array_column($profile['literals'], 'obligation'));
    foreach (['RP-ID-TARGET', 'RP-INSTALL', 'RP-SEC-LIFECYCLE'] as $identifier) {
        if (($declaredFor[$identifier] ?? 0) === 0) {
            $statuses[$identifier] = ['status' => 'FAIL', 'reason' => 'the profile declares no literal carrier for this obligation'];
        }
    }
    foreach ($profile['literals'] as $literal) {
        $identifier = $literal['obligation'];
        if (!isset($statuses[$identifier]) || $statuses[$identifier]['status'] === 'FAIL') {
            continue;
        }
        $text = $literal['historical'] ? $literal['text'] : str_replace('{target}', $target, $literal['text']);
        $count = releaseLiteralCount($read($literal['file']), $literal['kind'], $text);
        if ($count !== 1) {
            $statuses[$identifier] = ['status' => 'FAIL', 'reason' => sprintf('a declared %s appears %d times in %s, not exactly once', $literal['kind'], $count, $literal['file'])];
        }
    }

    $carrier = releaseChangelogCarrier($read('CHANGELOG.md'));
    $statuses['RP-CL-STRUCT'] = $carrier === '## [' . $target . ']'
        ? ['status' => 'PASS', 'reason' => '']
        : ['status' => 'FAIL', 'reason' => 'the CHANGELOG carrier line is missing, dated or misplaced'];

    return ['a' => $statuses];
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
 * Checks the binding of one raw Semantic Review Record against independently computed facts. Returns every
 * problem found; it never reads the verdict values, so a bound record that carries a FAIL is still a valid,
 * counted record. The record's own claims are never trusted: every hash, blob and the qualification state are
 * compared with values recomputed from the candidate and independent evidence.
 *
 * @param array<array-key, mixed> $record
 * @param array{package: string, target: string, sha: string, tree: string, profileBlob: string, files: list<array{path: string, blob: string, gitSha256: string, composerSha256: string}>, state: array<array-key, mixed>|null} $context
 * @return list<string>
 */
function releaseRecordBindingProblems(array $record, array $context): array
{
    $problems = [];
    $reviewer = is_array($record['reviewer'] ?? null) ? ($record['reviewer']['identity'] ?? null) : null;
    $reviewedAt = $record['reviewedAt'] ?? null;
    if (!is_string($reviewer) || trim($reviewer) === '') {
        $problems[] = 'the reviewer identity is missing';
    }
    if (!is_string($reviewedAt) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-][0-9]{2}:[0-9]{2})\z/', $reviewedAt) !== 1) {
        $problems[] = 'the time of review is missing or malformed';
    }
    if (($record['method'] ?? null) !== RELEASE_REVIEW_METHOD) {
        $problems[] = 'the review method is not the reading of raw archive bytes';
    }
    if (($record['tree'] ?? null) !== $context['tree']) {
        $problems[] = 'the tree does not match the candidate';
    }
    if (!is_array($record['profile'] ?? null) || ($record['profile']['path'] ?? null) !== RELEASE_PROFILE_PATH || ($record['profile']['blob'] ?? null) !== $context['profileBlob']) {
        $problems[] = 'the profile path or blob does not match the candidate';
    }

    $expectedFiles = [];
    foreach ($context['files'] as $file) {
        $expectedFiles[$file['path']] = $file;
    }
    $reviewed = [];
    foreach (is_array($record['files'] ?? null) ? $record['files'] : [] as $file) {
        if (is_array($file) && is_string($file['path'] ?? null)) {
            $reviewed[$file['path']] = $file;
        }
    }
    ksort($expectedFiles);
    ksort($reviewed);
    if (array_keys($reviewed) !== array_keys($expectedFiles)) {
        $problems[] = 'the record does not cover exactly the files that review reads in full';
    } else {
        foreach ($expectedFiles as $path => $expected) {
            $actual = $reviewed[$path];
            if (($actual['blob'] ?? null) !== $expected['blob'] || ($actual['gitSha256'] ?? null) !== $expected['gitSha256']
                || ($actual['composerSha256'] ?? null) !== $expected['composerSha256']
            ) {
                $problems[] = "a blob or an archive hash differs for $path";
            }
        }
    }

    if ($context['state'] === null) {
        $problems[] = 'no independently established qualification state was supplied';
    } elseif (!is_array($record['qualificationState'] ?? null) || releaseNormalize($record['qualificationState']) !== releaseNormalize($context['state'])) {
        $problems[] = 'the qualification state differs from the independently established state';
    }

    $verdicts = is_array($record['verdicts'] ?? null) ? $record['verdicts'] : [];
    $required = releaseSemanticIdentifiers();
    sort($required);
    $given = array_keys($verdicts);
    sort($given);
    if ($given !== $required) {
        $problems[] = 'the record does not carry exactly one verdict for each semantic obligation';
    }
    foreach ($required as $identifier) {
        $verdict = is_array($verdicts[$identifier] ?? null) ? $verdicts[$identifier] : [];
        if (!in_array($verdict['verdict'] ?? null, ['PASS', 'FAIL'], true) || !is_string($verdict['location'] ?? null) || trim($verdict['location']) === ''
            || !is_string($verdict['reason'] ?? null) || trim($verdict['reason']) === ''
        ) {
            $problems[] = "the verdict for $identifier is missing a verdict, location or reason";
        }
    }

    return $problems;
}

/**
 * Judges the Semantic Review Records offered by the one declared source for this attempt. Exactly one record
 * must claim this package, target and SHA: none, several, or one that cannot be read is ambiguity and prevents
 * qualification, and a FAIL verdict is never replaced by another record's PASS. The hash is computed here from
 * the actual bytes of the record. Authenticity, reviewer authority and independence are properties that no
 * mechanism is declared for yet, so they are never established: this result is never PASS.
 *
 * @param array{package: string, target: string, sha: string, tree: string, profileBlob: string, files: list<array{path: string, blob: string, gitSha256: string, composerSha256: string}>, state: array<array-key, mixed>|null} $context
 * @param list<string> $records The raw bytes of every record that the source holds.
 * @return array{status: 'PASS'|'NOT QUALIFIED', reasons: list<string>, recordSha256: ?string, acceptedRecordSha256: ?string}
 */
function releaseAssessRecords(array $context, array $records): array
{
    $reasons = [];
    $claimed = [];
    foreach ($records as $index => $bytes) {
        try {
            $record = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $reasons[] = 'record ' . ($index + 1) . ' cannot be read, so it is ambiguous';

            continue;
        }
        if (!is_array($record) || array_is_list($record)) {
            $reasons[] = 'record ' . ($index + 1) . ' is not a JSON object, so it is ambiguous';

            continue;
        }
        // A record for another package, target or SHA is history of another attempt and is not counted.
        if (($record['package'] ?? null) === $context['package'] && ($record['target'] ?? null) === $context['target'] && ($record['sha'] ?? null) === $context['sha']) {
            $claimed[] = [$bytes, $record];
        }
    }
    $count = count($claimed);
    if ($count !== 1 || $reasons !== []) {
        $reasons[] = $count === 0 ? 'no record claims this SHA and target' : ($count > 1 ? 'more than one record claims this SHA and target' : 'an unreadable record makes the set ambiguous');

        return ['status' => 'NOT QUALIFIED', 'reasons' => $reasons, 'recordSha256' => null, 'acceptedRecordSha256' => null];
    }

    [$bytes, $record] = $claimed[0];
    $hash = hash('sha256', $bytes);
    foreach (releaseRecordBindingProblems($record, $context) as $problem) {
        $reasons[] = $problem;
    }
    $verdicts = is_array($record['verdicts'] ?? null) ? $record['verdicts'] : [];
    foreach (releaseSemanticIdentifiers() as $identifier) {
        $verdict = is_array($verdicts[$identifier] ?? null) ? ($verdicts[$identifier]['verdict'] ?? null) : null;
        if ($verdict === 'FAIL') {
            $reasons[] = "the semantic verdict for $identifier is FAIL";
        }
    }
    $reasons[] = 'authenticity, reviewer authority and independence are not established: no mechanism is declared for them';

    return ['status' => 'NOT QUALIFIED', 'reasons' => $reasons, 'recordSha256' => $hash, 'acceptedRecordSha256' => null];
}

/**
 * The gate result of §2.5.1. A failed or missing mechanical component is FAIL and cannot be overridden by
 * semantic review. Only with every mechanical component passing does the semantic record decide.
 *
 * @param array<string, array{status: string, reason: string}> $mechanical Every obligation with an `A` component.
 * @param array{status: 'PASS'|'NOT QUALIFIED', reasons: list<string>, acceptedRecordSha256: ?string, recordSha256?: ?string} $semantic
 * @param list<array{id: string, status: string, blocking: bool}> $local
 * @return array{result: 'FAIL'|'NOT QUALIFIED'|'RAV PASS', central: string, local: string}
 */
function releaseDecide(array $mechanical, array $semantic, array $local): array
{
    $expected = array_keys(array_filter(RELEASE_REQUIRED_MODES, static fn(string $mode): bool => in_array('A', releaseModeComponents($mode) ?? [], true)));
    $central = 'CONFORMANT';
    foreach ($expected as $identifier) {
        if (($mechanical[$identifier]['status'] ?? null) !== 'PASS') {
            $central = 'FAIL';
        }
    }
    if ($central === 'CONFORMANT' && $semantic['status'] !== 'PASS') {
        $central = 'NOT QUALIFIED';
    }
    $blocked = [] !== array_filter($local, static fn(array $rule): bool => $rule['status'] === 'FAIL' && $rule['blocking']);
    $result = match ($central) {
        'FAIL' => 'FAIL',
        'NOT QUALIFIED' => 'NOT QUALIFIED',
        default => $blocked ? 'NOT QUALIFIED' : 'RAV PASS',
    };
    $localState = [] !== array_filter($local, static fn(array $rule): bool => $rule['status'] === 'FAIL')
        ? ($blocked ? 'BLOCKED' : 'ADVISORY FAIL')
        : 'CLEAN';

    return ['result' => $result, 'central' => $central, 'local' => $localState];
}
