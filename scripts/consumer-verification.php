<?php

declare(strict_types=1);

/**
 * Runs Composer consumer and coexistence verification on two fresh services for the selected cell.
 */

use Maatify\PhpPersistence\Tooling\IntegrationInterrupted;
use Maatify\PhpPersistence\Tooling\OrchestrationBudget;

require __DIR__ . '/integration-support.php';

const CONSUMER_PACKAGE = 'maatify/php-persistence';
const LEGACY_PACKAGE = 'maatify/persistence';
const LEGACY_RELEASE = '1.4.0';
const LEGACY_RELEASE_REF = 'fc1459b49fe5af5ead17814eeb3ada7a3fa81791';
const LEGACY_SOURCE_REF = '1f6a7aafe601090b7e55f60d83794364afdefe67';
const CONSUMER_CELL = 'mysql-8.4.13';

/**
 * @param list<string> $command
 * @param array<string, string> $environment
 */
function consumerCommand(array $command, string $directory, array $environment = []): string
{
    if (remainingWorkSeconds() < 1) {
        throw new RuntimeException('Consumer verification time budget exhausted');
    }

    [$status, $out, $error] = execute($command, $environment, $directory, boxed(180));
    if ($status !== 0) {
        throw new RuntimeException($command[0] . ' failed (' . $status . '): ' . $error);
    }

    return trim($out);
}

/** @param array<string, mixed> $config */
function writeConsumerManifest(string $directory, array $config): void
{
    if (!mkdir($directory, 0700) || file_put_contents($directory . '/composer.json', json_encode($config, JSON_THROW_ON_ERROR)) === false) {
        throw new RuntimeException('Cannot create clean consumer project');
    }
}

/**
 * Creates one independent Composer root and verifies a production installation before running its scenario.
 *
 * @param array<string, string> $environment
 * @param array<string, mixed> $policy
 */
function runConsumerRoot(string $workspace, string $scenario, string $candidateRef, string $candidateTree, array $environment, array $policy): int
{
    $directory = $workspace . '/' . $scenario;
    $candidateVersion = 'dev-candidate';
    $legacyVersion = $scenario === 'coexistence' ? LEGACY_RELEASE : 'dev-baseline';
    $legacyRef = $scenario === 'coexistence' ? LEGACY_RELEASE_REF : LEGACY_SOURCE_REF;
    $candidateRepository = [
        'type' => 'path',
        'url' => $workspace . '/candidate',
        'options' => ['symlink' => false, 'reference' => 'none', 'versions' => [CONSUMER_PACKAGE => $candidateVersion]],
    ];
    $repositories = [$candidateRepository];
    if ($scenario === 'differential') {
        $repositories[] = [
            'type' => 'path',
            'url' => $workspace . '/persistence-' . LEGACY_SOURCE_REF,
            'options' => [
                'symlink' => false,
                'reference' => 'none',
                'versions' => [LEGACY_PACKAGE => $legacyVersion],
            ],
        ];
    }

    $manifest = [
        'name' => 'verification/consumer',
        'repositories' => $repositories,
        'require' => [CONSUMER_PACKAGE => $candidateVersion, LEGACY_PACKAGE => $legacyVersion],
        'config' => ['policy' => $policy],
    ];
    writeConsumerManifest($directory, $manifest);
    $composerEnvironment = [
        'COMPOSER' => $directory . '/composer.json',
        'COMPOSER_HOME' => $directory . '/composer-home',
        'COMPOSER_CACHE_DIR' => $directory . '/composer-cache',
        'COMPOSER_VENDOR_DIR' => $directory . '/vendor',
    ];
    consumerCommand(['composer', 'install', '--no-dev', '--no-interaction', '--prefer-dist', '--no-progress'], $directory, $composerEnvironment);
    consumerCommand(['composer', 'check-platform-reqs', '--no-dev'], $directory, $composerEnvironment);

    $lock = json_decode((string) file_get_contents($directory . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($lock) || !is_array($lock['packages'] ?? null)) {
        throw new RuntimeException('Invalid production lock metadata');
    }

    $lockedPackages = [];
    foreach ($lock['packages'] as $package) {
        if (is_array($package) && is_string($package['name'] ?? null)) {
            $name = $package['name'];
            if (isset($lockedPackages[$name])) {
                throw new RuntimeException('Duplicate package in production lock metadata');
            }

            $lockedPackages[$name] = $package;
        }
    }
    $legacy = $lockedPackages[LEGACY_PACKAGE] ?? null;
    if (!isset($lockedPackages[CONSUMER_PACKAGE]) || $legacy === null) {
        throw new RuntimeException('Installed lock does not identify the intended dependencies');
    }

    if ($scenario === 'coexistence') {
        $dist = $legacy['dist'] ?? null;
        if (!in_array($legacy['version'] ?? null, [LEGACY_RELEASE, 'v' . LEGACY_RELEASE], true)
            || !is_array($dist) || ($dist['reference'] ?? null) !== LEGACY_RELEASE_REF
        ) {
            throw new RuntimeException('DEC-016 requires the exact published legacy coexistence fixture in composer.lock');
        }

        // Composer matches abandoned ignores by package name. Apply this rule
        // only after confirming the exact version and dist reference above.
        $abandoned = $policy['abandoned'] ?? null;
        if (!is_array($abandoned) || ($abandoned['audit'] ?? null) !== 'fail' || array_key_exists('ignore', $abandoned)) {
            throw new RuntimeException('DEC-016 requires the default abandoned audit policy with no existing ignores');
        }
        $abandoned['ignore'] = [
            LEGACY_PACKAGE => [
                'constraint' => LEGACY_RELEASE,
                'on-block' => false,
                'reason' => 'DEC-016: the exact legacy release is used only to verify migration coexistence.',
            ],
        ];
        $manifest['config']['policy']['abandoned'] = $abandoned;
        $auditManifest = json_encode($manifest, JSON_THROW_ON_ERROR);
        if (file_put_contents($directory . '/composer.json', $auditManifest) !== strlen($auditManifest)) {
            throw new RuntimeException('Cannot configure the scoped coexistence audit');
        }
    }

    $audit = consumerCommand(['composer', 'audit', '--no-dev', '--no-interaction', '--abandoned=fail'], $directory, $composerEnvironment);
    echo $audit . "\n";

    $candidateClass = '/src/Transaction/Repository/PdoTransactionRunner.php';
    $installedPath = $directory . '/vendor/' . CONSUMER_PACKAGE;
    $sourceDigest = hash_file('sha256', $workspace . '/candidate' . $candidateClass);
    if (is_link($installedPath) || $sourceDigest === false || $sourceDigest !== hash_file('sha256', $installedPath . $candidateClass)
        || is_dir($installedPath . '/tests') || is_dir($installedPath . '/harness')) {
        throw new RuntimeException('Candidate installation is not an independent copy of the exact artifact');
    }

    consumerCommand(['tar', '-xf', $workspace . '/harness.tar', '-C', $directory], $workspace);
    if (remainingWorkSeconds() < 1) {
        throw new RuntimeException('Consumer verification time budget exhausted before running ' . $scenario);
    }
    echo "CONSUMER-INSTALL scenario={$scenario} candidate={$candidateRef} tree={$candidateTree} legacy={$legacyRef}\n";

    $status = passthrough([PHP_BINARY, $directory . '/consumer.php', $scenario], $environment, $directory, boxed(120), databaseWork: true);
    if ($status !== 0) {
        return $status;
    }

    $exampleDirectory = $directory . '/examples';
    if (! mkdir($exampleDirectory, 0700)) {
        throw new RuntimeException('Cannot create consumer example directory');
    }
    $examples = [
        'transaction_basic_usage.php',
        'pagination_basic_usage.php',
        'ordering_basic_usage.php',
        'ordering_protected_usage.php',
        'ordering_unique_usage.php',
        'pagination_snapshot_usage.php',
        'pagination_keyset_usage.php',
        'verified_transaction_usage.php',
        'safe_matched_mutation_usage.php',
        'safe_matched_identity_usage.php',
        'guarded_non_strict_matched_identity_usage.php',
        'bound_matched_identity_usage.php',
        'bound_matched_transaction_usage.php',
        'composite_resource_scope_usage.php',
        'pagination_static_sort_usage.php',
        'pagination_dynamic_sort_usage.php',
        'pagination_page_read_usage.php',
        'transaction_attempt_usage.php',
    ];
    // Needs application objects: copied byte-verified and loaded by a harness scenario, never run on its own.
    $loadOnlyExamples = ['pagination_host_snapshot_usage.php'];
    foreach (['_bootstrap.php', ...$examples, ...$loadOnlyExamples] as $example) {
        $relativePath = '/examples/' . $example;
        $archivedDigest = hash_file('sha256', $workspace . '/candidate' . $relativePath);
        if ($archivedDigest === false || $archivedDigest !== hash_file('sha256', $installedPath . $relativePath)) {
            throw new RuntimeException('Installed example differs from the candidate archive: ' . $example);
        }
        if (! copy($installedPath . $relativePath, $exampleDirectory . '/' . $example)) {
            throw new RuntimeException('Cannot copy the installed example: ' . $example);
        }
    }

    $publicApiScenarios = [
        'keyset-api.php',
        'page-read-api.php',
        'transaction-attempt-api.php',
        'host-snapshot-api.php',
        'host-snapshot-example.php',
        'protected-transaction-api.php',
        'safe-matched-mutation-api.php',
        'safe-matched-identity-api.php',
        'bound-matched-identity-api.php',
        'bound-matched-transaction-api.php',
        'composite-resource-scope-api.php',
        'safe-matched-mutation-contention.php',
    ];
    foreach ($publicApiScenarios as $publicApiScenario) {
        $status = passthrough([PHP_BINARY, $directory . '/' . $publicApiScenario], $environment, $directory, boxed(120), databaseWork: true);
        if ($status !== 0) {
            return $status;
        }
    }
    foreach ($examples as $example) {
        echo "--- installed example: $example\n";
        $status = passthrough([PHP_BINARY, $exampleDirectory . '/' . $example], $environment, $directory, boxed(120), databaseWork: true);
        if ($status !== 0) {
            return $status;
        }
    }

    return 0;
}

function cleanupConsumerWorkspace(string $workspace): bool
{
    [$cleanupStatus] = execute(['rm', '-rf', '--', $workspace]);
    if ($cleanupStatus !== 0 || file_exists($workspace)) {
        fwrite(STDERR, "Consumer workspace cleanup failed\n");

        return false;
    }

    return true;
}

/** @param array<string, string> $environment */
function verifyConsumer(string $root, string $candidateRef, string $candidateTree, array $environment, int $suiteTimeout): int
{
    $overallDeadline = OrchestrationBudget::$deadline;
    $deadline = suiteDeadline($overallDeadline, microtime(true), $suiteTimeout, reserveSeconds());
    if ($deadline === null) {
        fwrite(STDERR, "Consumer verification time budget exhausted before suite startup\n");

        return EXIT_INFRASTRUCTURE;
    }

    $workspace = sys_get_temp_dir() . '/pp-consumer-' . bin2hex(random_bytes(12));
    if (!mkdir($workspace, 0700)) {
        throw new RuntimeException('Cannot create consumer workspace');
    }

    $status = EXIT_INFRASTRUCTURE;
    try {
        OrchestrationBudget::$deadline = $deadline;
        $archive = $workspace . '/candidate.tar';
        consumerCommand(['git', 'archive', '--format=tar', '--output=' . $archive, $candidateRef], $root);
        $archiveDigest = hash_file('sha256', $archive);
        if ($archiveDigest === false) {
            throw new RuntimeException('Cannot hash the candidate archive');
        }
        echo "CONSUMER-ARCHIVE candidate={$candidateRef} tree={$candidateTree} sha256={$archiveDigest}\n";
        if (!mkdir($workspace . '/candidate', 0700)) {
            throw new RuntimeException('Cannot create candidate artifact directory');
        }
        consumerCommand(['tar', '-xf', $archive, '-C', $workspace . '/candidate'], $root);
        consumerCommand(['git', 'archive', '--format=tar', '--output=' . $workspace . '/harness.tar', $candidateRef . ':harness'], $root);
        $manifest = json_decode((string) file_get_contents($workspace . '/candidate/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $config = is_array($manifest) ? ($manifest['config'] ?? null) : null;
        if (!is_array($config) || !is_array($config['policy'] ?? null)) {
            throw new RuntimeException('Missing Composer policy in the candidate archive');
        }
        /** @var array<string, mixed> $policy */
        $policy = $config['policy'];
        $legacyArchive = $workspace . '/legacy.tar.gz';
        consumerCommand([
            'curl',
            '--fail',
            '--silent',
            '--show-error',
            '--location',
            '--output',
            $legacyArchive,
            'https://codeload.github.com/Maatify/persistence/tar.gz/' . LEGACY_SOURCE_REF,
        ], $workspace);
        consumerCommand(['tar', '-xzf', $legacyArchive], $workspace);

        $status = EXIT_TEST_FAILURE;
        if (runConsumerRoot($workspace, 'coexistence', $candidateRef, $candidateTree, $environment, $policy) === 0
            && runConsumerRoot($workspace, 'differential', $candidateRef, $candidateTree, $environment, $policy) === 0
        ) {
            $status = 0;
        }
    } catch (RuntimeException $exception) {
        fwrite(STDERR, $exception->getMessage() . "\n");
    } finally {
        OrchestrationBudget::$deadline = $overallDeadline;
        try {
            if (!cleanupConsumerWorkspace($workspace) && $status === 0) {
                $status = EXIT_INFRASTRUCTURE;
            }
        } catch (IntegrationInterrupted $interruption) {
            cleanupConsumerWorkspace($workspace);

            throw $interruption;
        }
    }

    return $status;
}

$root = dirname(__DIR__);
$arguments = $_SERVER['argv'] ?? null;
if (!is_array($arguments) || count($arguments) !== 1) {
    fail(EXIT_USAGE, 'Usage: composer test:consumer');
}
foreach (['PP_UP_TIMEOUT_SECONDS', 'PP_TEARDOWN_TIMEOUT_SECONDS'] as $setting) {
    secondsFromEnvironment($setting, 1);
}
$suiteTimeout = secondsFromEnvironment('PP_SUITE_TIMEOUT_SECONDS', 900);
startBudget();

foreach ([['docker', 'compose', 'version'], ['docker', 'info'], ['composer', '--version'], ['git', '--version'], ['curl', '--version'], ['tar', '--version']] as $check) {
    [$status] = execute($check);
    if ($status !== 0) {
        fail(EXIT_INFRASTRUCTURE, 'Prerequisite failed: ' . implode(' ', $check));
    }
}
if (!extension_loaded('pdo_mysql')) {
    fail(EXIT_INFRASTRUCTURE, 'Prerequisite failed: ext-pdo_mysql is not loaded');
}

try {
    $candidateRef = consumerCommand(['git', 'rev-parse', 'HEAD'], $root);
    $candidateTree = consumerCommand(['git', 'rev-parse', $candidateRef . '^{tree}'], $root);
} catch (RuntimeException $exception) {
    fail(EXIT_INFRASTRUCTURE, $exception->getMessage());
}
$cells = loadMatrix($root)['cells'];
$requested = getenv('PP_DB_CELL');
$cellKey = $requested === false || $requested === '' ? CONSUMER_CELL : $requested;
if (!isset($cells[$cellKey]) || !$cells[$cellKey]['required']) {
    fail(EXIT_USAGE, 'Choose a required database cell for consumer verification.');
}
$cell = $cells[$cellKey];
$options = ['cell' => $cellKey, 'freshRuns' => 2, 'suitePasses' => 1];
for ($run = 1; $run <= $options['freshRuns']; $run++) {
    if (remainingWorkSeconds() < 1) {
        fail(EXIT_INFRASTRUCTURE, 'No time remains for another clean consumer lifecycle');
    }

    $status = lifecycle($root, $cellKey, $cell, $options, $run, static fn(array $environment): int => verifyConsumer($root, $candidateRef, $candidateTree, $environment, $suiteTimeout));
    if ($status !== 0) {
        exit($status);
    }
}
echo "CONSUMER VERIFICATION OK (two clean lifecycles)\n";
