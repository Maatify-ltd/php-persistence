<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Tooling\IntegrationInterrupted;

require_once dirname(__DIR__, 3) . '/scripts/integration-support.php';

/**
 * Runs the real 1205 case with an explicit startup policy in a disposable
 * pinned Integration database. The regular Integration matrix is unchanged.
 *
 * Usage: php tests/Integration/Support/verify-matched-mutation-timeout.php <cell> <ON|OFF>
 */

$root = dirname(__DIR__, 3);
$arguments = $argv ?? [];
$cellKey = $arguments[1] ?? '';
$mode = $arguments[2] ?? '';
$matrix = loadMatrix($root);
if (count($arguments) !== 3 || !isset($matrix['cells'][$cellKey]) || !in_array($mode, ['ON', 'OFF'], true)) {
    fail(EXIT_USAGE, 'Usage: php tests/Integration/Support/verify-matched-mutation-timeout.php <cell> <ON|OFF>');
}

$cell = $matrix['cells'][$cellKey];
$phpunit = $root . '/vendor/bin/phpunit';
if (!is_file($phpunit) || !extension_loaded('pdo_mysql')) {
    fail(EXIT_INFRASTRUCTURE, 'Install Composer dependencies and ext-pdo_mysql before running the timeout fixture.');
}

startBudget();
$project = 'phppersist-it-' . bin2hex(random_bytes(4));
$environment = [
    'PP_COMPOSE_PROJECT' => $project,
    'PP_DB_IMAGE' => imageReference($cell),
    'PP_DB_ROOT_PASSWORD' => bin2hex(random_bytes(12)),
    'PP_DB_DATABASE' => 'php_persistence_it',
    'PP_DB_USER' => 'pp_it',
    'PP_DB_PASSWORD' => bin2hex(random_bytes(12)),
];
if ($cell['platform'] !== null) {
    $environment['DOCKER_DEFAULT_PLATFORM'] = $cell['platform'];
}

$override = tempnam(sys_get_temp_dir(), 'pp-matched-timeout-');
if ($override === false) {
    fail(EXIT_INFRASTRUCTURE, 'Cannot allocate the temporary Compose override.');
}
$compose = ['docker', 'compose', '--project-name', $project, '--file', $root . '/compose.integration.yaml', '--file', $override];
$status = EXIT_INFRASTRUCTURE;
try {
    if (file_put_contents($override, "services:\n  database:\n    command: ['--innodb-rollback-on-timeout=$mode']\n") === false) {
        throw new RuntimeException('Cannot write the temporary Compose override.');
    }
    if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM] as $signal) {
            pcntl_signal($signal, static function (): void {
                pcntl_signal(SIGINT, SIG_IGN);
                pcntl_signal(SIGTERM, SIG_IGN);

                throw new IntegrationInterrupted();
            });
        }
    }

    try {
        $status = runOnService(
            $root,
            $cellKey,
            $cell,
            ['cell' => $cellKey, 'freshRuns' => 1, 'suitePasses' => 1],
            $environment,
            $compose,
            static function (array $suiteEnvironment) use ($root, $phpunit, $mode): int {
                $observer = connect($suiteEnvironment, $suiteEnvironment['PHP_PERSISTENCE_IT_USER'], $suiteEnvironment['PHP_PERSISTENCE_IT_PASSWORD']);
                $actualMode = scalar($observer, 'SELECT @@GLOBAL.innodb_rollback_on_timeout');
                $expectedMode = $mode === 'ON' ? '1' : '0';
                echo 'MATCHED-TIMEOUT-SETTINGS ' . json_encode([
                    'version' => scalar($observer, 'SELECT VERSION()'),
                    'expected' => $expectedMode,
                    'actual' => $actualMode,
                ], JSON_THROW_ON_ERROR) . "\n";
                unset($observer);
                if ($actualMode !== $expectedMode) {
                    return EXIT_INFRASTRUCTURE;
                }

                $command = [
                    PHP_BINARY,
                    $phpunit,
                    '--testsuite',
                    'integration',
                    '--no-progress',
                    '--fail-on-empty-test-suite',
                    '--filter',
                    'testRealWaitTimeoutRetainsOrLosesHostWorkAccordingToServerPolicy',
                ];

                return passthrough(
                    $command,
                    $suiteEnvironment + ['PHP_PERSISTENCE_IT_EXPECT_ROLLBACK_ON_TIMEOUT' => $expectedMode],
                    $root,
                    boxed(90),
                    databaseWork: true,
                );
            },
        );
    } catch (IntegrationInterrupted) {
        $status = 130;
    } finally {
        try {
            $clean = teardown($compose, $project, $environment, $root);
        } catch (IntegrationInterrupted) {
            $clean = teardown($compose, $project, $environment, $root);
            $status = 130;
        }
        if (!$clean && $status === 0) {
            $status = EXIT_INFRASTRUCTURE;
        }
    }
} finally {
    unlink($override);
}

if ($status === 0) {
    echo "MATCHED-TIMEOUT OK cell=$cellKey innodb_rollback_on_timeout=$mode\n";
}
exit($status);
