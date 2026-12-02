<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Tooling\ReleaseObligationFailure;
use Maatify\PhpPersistence\Tooling\ReleaseUndeclaredAuthority;

require_once __DIR__ . '/integration-support.php';
require_once __DIR__ . '/release-verification.php';

const RELEASE_PACKAGE = 'maatify/php-persistence';

/** Exit status of a candidate whose mechanical checks pass but whose semantic evidence is missing or not PASS. */
const RELEASE_EXIT_NOT_QUALIFIED = 4;

const RELEASE_FILES = [
    'composer.json',
    'LICENSE',
    'README.md',
    'CHANGELOG.md',
    'SECURITY.md',
    'PHP_PERSISTENCE_PACKAGE_REFERENCE.md',
    'CONTRIBUTING.md',
    'docs/guides/CONSUMER_VERIFICATION.md',
    'docs/guides/RELEASE_ARTIFACT_VERIFICATION.md',
    'docs/guides/USAGE_GUIDE.md',
    RELEASE_PROFILE_PATH,
    'examples/_bootstrap.php',
    'examples/ordering_basic_usage.php',
    'examples/ordering_unique_usage.php',
    'examples/pagination_basic_usage.php',
    'examples/pagination_dynamic_sort_usage.php',
    'examples/pagination_host_snapshot_usage.php',
    'examples/pagination_keyset_usage.php',
    'examples/pagination_page_read_usage.php',
    'examples/pagination_snapshot_usage.php',
    'examples/pagination_static_sort_usage.php',
    'examples/transaction_attempt_usage.php',
    'examples/transaction_basic_usage.php',
    'examples/verified_transaction_usage.php',
    'examples/safe_matched_mutation_usage.php',
    'examples/safe_matched_identity_usage.php',
    'llms.txt',
];

/** Accepts an exact SemVer target such as 1.1.0 or 1.1.0-rc.1, never a range, a tag prefix or a branch. */
function releaseTargetIsValid(string $target): bool
{
    return preg_match('/\A(?:0|[1-9][0-9]*)[.](?:0|[1-9][0-9]*)[.](?:0|[1-9][0-9]*)(?:-[0-9A-Za-z]+(?:[.][0-9A-Za-z]+)*)?\z/', $target) === 1;
}

/**
 * @param list<string> $arguments
 * @param array<string, string> $environment
 */
function releaseCommand(array $arguments, string $directory, array $environment = []): string
{
    [$status, $output, $errors] = execute($arguments, $environment, $directory, 90);
    if ($status !== 0) {
        throw new RuntimeException(sprintf('%s failed (%d): %s', $arguments[0], $status, trim($errors)));
    }

    return trim($output);
}

function releaseFile(string $path): string
{
    $contents = file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException('Cannot read release file: ' . basename($path));
    }

    return $contents;
}

/** RP-MANIFEST: the Composer manifest identifies the exact package and its production autoload. */
function verifyReleaseManifest(string $directory): void
{
    try {
        $manifest = json_decode(releaseFile($directory . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ReleaseObligationFailure('RP-MANIFEST', 'Archived composer.json is not valid JSON');
    }
    $autoload = is_array($manifest) ? ($manifest['autoload'] ?? null) : null;
    if (!is_array($manifest) || ($manifest['name'] ?? null) !== RELEASE_PACKAGE
        || ($manifest['type'] ?? null) !== 'library' || ($manifest['license'] ?? null) !== 'proprietary'
        || array_key_exists('version', $manifest) || !is_array($autoload)
        || ($autoload['psr-4'] ?? null) !== ['Maatify\\PhpPersistence\\' => 'src/']
    ) {
        throw new ReleaseObligationFailure('RP-MANIFEST', 'Unexpected archived Composer identity or production autoload');
    }
}

/**
 * Loads the version-controlled verification profile of an archive directory.
 *
 * @return array{obligations: array<string, string>, literals: list<array{obligation: string, file: string, kind: string, text: string, historical: bool}>, reviewFiles: list<string>, localPolicy: list<array{id: string, file: string, forbid: string, blocking: bool}>}
 */
function releaseLoadProfile(string $directory): array
{
    return releaseProfileParse(releaseFile($directory . '/' . RELEASE_PROFILE_PATH));
}

/**
 * Applies the mechanical `A` components that read the presentation documents of one archive directory: the
 * manifest, the declared literals, the CHANGELOG carrier and the package's local policy. The release claims
 * also require separate semantic review, which this check never replaces.
 *
 * @param array{obligations: array<string, string>, literals: list<array{obligation: string, file: string, kind: string, text: string, historical: bool}>, reviewFiles: list<string>, localPolicy: list<array{id: string, file: string, forbid: string, blocking: bool}>} $profile
 * @return array{a: array<string, array{status: string, reason: string}>, local: list<array{id: string, status: string, blocking: bool}>}
 */
function verifyReleasePresentation(string $directory, string $target, array $profile): array
{
    verifyReleaseManifest($directory);
    $assessment = releaseAssessPresentation($profile, $target, static fn(string $path): string => releaseFile($directory . '/' . $path));
    $assessment['a']['RP-MANIFEST'] = ['status' => 'PASS', 'reason' => ''];

    return $assessment;
}

/** Fails with the first mechanical problem; the published verifier needs a plain accept or reject. */
function requireReleasePresentation(string $directory, string $target): void
{
    foreach (verifyReleasePresentation($directory, $target, releaseLoadProfile($directory))['a'] as $identifier => $status) {
        if ($status['status'] !== 'PASS') {
            throw new RuntimeException($identifier . ' failed: ' . $status['reason']);
        }
    }
}

/**
 * RP-FILES and RP-DIST: checks the archive inventory against the allowed and required paths, then compares
 * extracted bytes with the selected commit. Rejects duplicate paths, unexpected files and private key markers.
 * Returns the sorted file list for evidence. The presentation checks run separately on the extracted directory.
 *
 * @param non-empty-list<string> $requiredFiles
 * @return list<string>
 *
 * @throws ReleaseObligationFailure
 */
function verifyReleaseArchive(string $archive, string $workspace, string $source, string $label, array $requiredFiles): array
{
    $files = [];
    foreach (explode("\n", releaseCommand(['tar', '-tf', $archive], $workspace)) as $entry) {
        $path = rtrim($entry, '/');
        if ($path === '' || preg_match('~^(?:src|docs|examples)(?:/|$)|^(?:' . implode('|', array_map(
            static fn(string $file): string => preg_quote($file, '~'),
            [...RELEASE_FILES, 'AGENTS.md', 'CODE_OF_CONDUCT.md'],
        )) . ')$~D', $path) !== 1
            || preg_match('~(?:^|/)(?:[.]\.?|[.]env[^/]*|[.]git[^/]*|[.]idea|[.]vscode|vendor|tests|harness|composer[.]lock|auth[.]json)(?:/|$)|[.](?:key|pem|pfx|p12)$~iD', $path) !== 0
        ) {
            throw new ReleaseObligationFailure('RP-DIST', $label . ' contains an unexpected archive path: ' . $path);
        }
        if (!str_ends_with($entry, '/')) {
            $files[] = $path;
        }
    }
    if (count($files) !== count(array_unique($files))) {
        throw new ReleaseObligationFailure('RP-DIST', $label . ' contains duplicate paths');
    }
    if (array_diff($requiredFiles, $files) !== []) {
        throw new ReleaseObligationFailure('RP-FILES', $label . ' omits required files: ' . implode(', ', array_slice(array_values(array_diff($requiredFiles, $files)), 0, 5)));
    }

    $directory = $workspace . '/' . $label;
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Cannot create archive inspection directory');
    }
    releaseCommand(['tar', '-xf', $archive, '-C', $directory], $workspace);
    foreach ($files as $path) {
        if (is_link($directory . '/' . $path) || !is_file($source . '/' . $path)) {
            throw new ReleaseObligationFailure('RP-DIST', $label . ' contains an unexpected file type or untracked file: ' . $path);
        }
        $contents = releaseFile($directory . '/' . $path);
        if ($contents !== releaseFile($source . '/' . $path)) {
            throw new ReleaseObligationFailure('RP-DIST', $label . ' contents do not match the selected commit: ' . $path);
        }
        if (preg_match('/-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----/', $contents) === 1) {
            throw new ReleaseObligationFailure('RP-DIST', $label . ' contains private key material: ' . $path);
        }
    }
    sort($files);

    return $files;
}

// The published verifier reuses the release file set and presentation checks.
$scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
if (!is_string($scriptFilename) || realpath($scriptFilename) !== __FILE__) {
    return;
}

const RELEASE_USAGE = 'Usage: composer release:verify -- --target=<exact SemVer> --sha=<full commit SHA> [--qualification-state=<file>] [--accepted-record-sha256=<hash>] [--review-record=<file>]...';

$root = dirname(__DIR__);
$target = null;
$sha = null;
$statePath = null;
$retainedHash = null;
$recordPaths = [];
foreach (array_slice(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 1) as $argument) {
    if (!is_string($argument)) {
        fail(EXIT_USAGE, RELEASE_USAGE);
    }
    if (preg_match('/\A--target=(.+)\z/Ds', $argument, $m) === 1 && $target === null && releaseTargetIsValid($m[1])) {
        $target = $m[1];
    } elseif (preg_match('/\A--sha=([0-9a-f]{40})\z/D', $argument, $m) === 1 && $sha === null) {
        $sha = $m[1];
    } elseif (preg_match('/\A--qualification-state=(.+)\z/Ds', $argument, $m) === 1 && $statePath === null) {
        $statePath = $m[1];
    } elseif (preg_match('/\A--accepted-record-sha256=([0-9a-f]{64})\z/D', $argument, $m) === 1 && $retainedHash === null) {
        $retainedHash = $m[1];
    } elseif (preg_match('/\A--review-record=(.+)\z/Ds', $argument, $m) === 1) {
        $recordPaths[] = $m[1];
    } else {
        fail(EXIT_USAGE, RELEASE_USAGE);
    }
}
if ($target === null || $sha === null) {
    fail(EXIT_USAGE, RELEASE_USAGE);
}

$workspace = sys_get_temp_dir() . '/pp-release-' . bin2hex(random_bytes(12));
if (!mkdir($workspace, 0700)) {
    fail(EXIT_INFRASTRUCTURE, 'Cannot create release verification workspace');
}

$status = EXIT_TEST_FAILURE;
$tree = '';
try {
    if (releaseCommand(['git', 'rev-parse', $sha . '^{commit}'], $root) !== $sha) {
        throw new RuntimeException('Release SHA must name the exact selected commit');
    }
    $tree = releaseCommand(['git', 'rev-parse', $sha . '^{tree}'], $root);
    $objects = releaseCommand(['git', 'ls-tree', '-r', $sha], $root);
    if (preg_match('/^(?:120000|160000) /m', $objects) !== 0) {
        throw new RuntimeException('Release source contains symbolic links or submodules');
    }
    echo "RAV candidate target={$target} sha={$sha} tree={$tree} package=" . RELEASE_PACKAGE . "\n";

    $source = $workspace . '/source';
    releaseCommand(['git', 'clone', '--quiet', '--shared', '--no-checkout', $root, $source], $workspace);
    releaseCommand(['git', '-c', 'advice.detachedHead=false', 'checkout', '--detach', $sha], $source);
    $runtime = releaseCommand(['git', 'ls-tree', '-r', '--name-only', $sha, '--', 'src'], $source);
    if ($runtime === '') {
        throw new RuntimeException('Release source has no runtime files');
    }
    $requiredFiles = [...RELEASE_FILES, ...explode("\n", $runtime)];

    releaseCommand(['git', 'archive', '--format=tar', '--output=' . $workspace . '/git.tar', $sha], $source);
    releaseCommand(['composer', 'archive', '--no-interaction', '--no-plugins', '--no-scripts', '--format=tar', '--dir=' . $workspace, '--file=composer'], $source, [
        'COMPOSER' => $source . '/composer.json',
        'COMPOSER_HOME' => $workspace . '/composer-home',
    ]);

    // Every mechanical component is FAIL until it has actually passed on both archives: missing or inconclusive is FAIL.
    $mechanical = [];
    foreach (RELEASE_REQUIRED_MODES as $identifier => $mode) {
        if (in_array('A', releaseModeComponents($mode) ?? [], true)) {
            $mechanical[$identifier] = ['status' => 'FAIL', 'reason' => 'not evaluated'];
        }
    }
    $local = [];
    $archiveHashes = [];
    $profile = null;
    $blockingFailure = null;
    try {
        foreach (['git', 'composer'] as $label) {
            $archive = $workspace . '/' . $label . '.tar';
            $files = verifyReleaseArchive($archive, $workspace, $source, $label, $requiredFiles);
            $archiveHashes[$label] = hash_file('sha256', $archive);
            echo 'RAV INVENTORY ' . json_encode(['archive' => $label, 'sha256' => $archiveHashes[$label], 'files' => $files], JSON_THROW_ON_ERROR) . "\n";
        }
        // Both archives are byte-identical to the tree for every required file; the profile and presentation are read from them.
        $profile = releaseLoadProfile($workspace . '/git');
        if (releaseFile($workspace . '/composer/' . RELEASE_PROFILE_PATH) !== releaseFile($workspace . '/git/' . RELEASE_PROFILE_PATH)) {
            throw new ReleaseObligationFailure('RP-DIST', 'The profile differs between the two archives');
        }
        $mechanical['RP-FILES'] = ['status' => 'PASS', 'reason' => ''];
        $mechanical['RP-DIST'] = ['status' => 'PASS', 'reason' => ''];
        $perArchive = [];
        foreach (['git', 'composer'] as $label) {
            $assessment = verifyReleasePresentation($workspace . '/' . $label, $target, $profile);
            foreach ($assessment['a'] as $identifier => $result) {
                $perArchive[$identifier][$label] = $result;
            }
            $local = $assessment['local'];
        }
        // An obligation passes only when it passes on both archives.
        foreach ($perArchive as $identifier => $results) {
            $failed = array_filter($results, static fn(array $result): bool => $result['status'] !== 'PASS');
            $mechanical[$identifier] = $failed === []
                ? ['status' => 'PASS', 'reason' => '']
                : ['status' => 'FAIL', 'reason' => implode('; ', array_map(static fn(string $label, array $result): string => $label . ': ' . $result['reason'], array_keys($failed), $failed))];
        }
    } catch (ReleaseObligationFailure $failure) {
        $identifier = $failure->obligation;
        if (isset($mechanical[$identifier])) {
            $mechanical[$identifier] = ['status' => 'FAIL', 'reason' => $failure->getMessage()];
        } else {
            // A malformed or inconsistent profile is not one obligation's failure: nothing could be evaluated.
            echo 'RAV ' . $identifier . ' FAIL ' . $failure->getMessage() . "\n";
        }
        $blockingFailure = $failure->getMessage();
    }

    // Independent facts for the semantic record: recomputed here, never read from the record.
    $recordContext = null;
    if ($blockingFailure === null) {
        $reviewed = [];
        foreach ($profile['reviewFiles'] as $path) {
            $reviewed[] = [
                'path' => $path,
                'blob' => releaseCommand(['git', 'rev-parse', $sha . ':' . $path], $source),
                'gitSha256' => hash('sha256', releaseFile($workspace . '/git/' . $path)),
                'composerSha256' => hash('sha256', releaseFile($workspace . '/composer/' . $path)),
            ];
        }
        $state = null;
        if ($statePath !== null) {
            $decoded = json_decode(releaseFile($statePath), true, 16, JSON_THROW_ON_ERROR);
            $state = is_array($decoded) && !array_is_list($decoded) ? $decoded : null;
        }
        $recordContext = [
            'package' => RELEASE_PACKAGE,
            'target' => $target,
            'sha' => $sha,
            'profileBlob' => releaseCommand(['git', 'rev-parse', $sha . ':' . RELEASE_PROFILE_PATH], $source),
            'files' => $reviewed,
            'state' => $state,
        ];
    }
    $records = array_map(static fn(string $path): string => releaseFile($path), $recordPaths);
    $semantic = $recordContext === null
        ? ['status' => 'NOT QUALIFIED', 'reasons' => ['semantic review is not reached while a mechanical component fails'], 'acceptedRecordSha256' => null]
        : releaseVerifySemantic($recordContext, $records, $retainedHash, new ReleaseUndeclaredAuthority());

    $decision = releaseDecide($mechanical, $semantic, $local);
    foreach ($mechanical as $identifier => $result) {
        echo 'RAV A ' . $identifier . ' ' . $result['status'] . ($result['reason'] === '' ? '' : ' ' . $result['reason']) . "\n";
    }
    foreach ($local as $rule) {
        echo 'RAV LOCAL-POLICY ' . $rule['id'] . ' ' . $rule['status'] . ($rule['blocking'] ? ' blocking' : ' advisory') . "\n";
    }
    echo 'RAV B ' . $semantic['status'] . ' ' . json_encode($semantic['reasons'], JSON_THROW_ON_ERROR) . "\n";
    echo 'RAV EVIDENCE ' . json_encode([
        'package' => RELEASE_PACKAGE,
        'target' => $target,
        'sha' => $sha,
        'tree' => $tree,
        'archives' => $archiveHashes,
        'profileBlob' => $recordContext['profileBlob'] ?? null,
        'acceptedRecordSha256' => $semantic['acceptedRecordSha256'],
        'central' => $decision['central'],
        'localPolicy' => $decision['local'],
        'result' => $decision['result'],
    ], JSON_THROW_ON_ERROR) . "\n";
    $status = match ($decision['result']) {
        'RAV PASS' => 0,
        'NOT QUALIFIED' => RELEASE_EXIT_NOT_QUALIFIED,
        default => EXIT_TEST_FAILURE,
    };
    echo 'RAV RESULT ' . $decision['result'] . " target={$target} sha={$sha} tree={$tree} package=" . RELEASE_PACKAGE . "\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Release artifact verification failed: ' . $exception->getMessage() . "\n");
    $status = EXIT_TEST_FAILURE;
} finally {
    [$cleanup] = execute(['rm', '-rf', '--', $workspace]);
    if ($cleanup !== 0 || file_exists($workspace)) {
        fwrite(STDERR, "Release verification workspace cleanup failed\n");
        $status = EXIT_INFRASTRUCTURE;
    }
}

exit($status);
