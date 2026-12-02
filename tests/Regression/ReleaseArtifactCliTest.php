<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression;

use Maatify\PhpPersistence\Tests\Support\Release\StableReleasePresentationFixture as Fixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/scripts/release-artifact.php';

/**
 * Runs the Release Artifact Verification command on a temporary, test-owned repository for the target `1.1.0`.
 * Git archives are real; `composer archive` is a stand-in so that the test needs no network, no live release
 * documentation and no local release tag. The command binds no authority, so it can reach FAIL or NOT QUALIFIED
 * and never RAV PASS: accepting a record needs a mechanism that a Decision Record declares.
 */
final class ReleaseArtifactCliTest extends TestCase
{
    private const MECHANICAL = ['RP-MANIFEST', 'RP-FILES', 'RP-DIST', 'RP-ID-TARGET', 'RP-INSTALL', 'RP-CL-STRUCT', 'RP-SEC-LIFECYCLE'];

    /** @return iterable<string, array{string, int, string, string, string}> */
    public static function specimens(): iterable
    {
        yield 'the qualified presentation reaches NOT QUALIFIED without a record' => ['qualified', RELEASE_EXIT_NOT_QUALIFIED, 'NOT QUALIFIED', '', ''];
        yield 'a record source that holds only another attempt\'s record' => ['qualified-source', RELEASE_EXIT_NOT_QUALIFIED, 'NOT QUALIFIED', '', 'no record claims'];
        yield 'a wrong exact target in the identity line' => ['wrong-target', 1, 'FAIL', 'RP-ID-TARGET', 'not exactly once'];
        yield 'a competing install command beside the correct one' => ['competing-install', 1, 'FAIL', 'RP-INSTALL', 'not exactly once'];
        yield 'a dated target heading' => ['dated-heading', 1, 'FAIL', 'RP-CL-STRUCT', 'carrier'];
        yield 'a missing lifecycle line' => ['no-lifecycle', 1, 'FAIL', 'RP-SEC-LIFECYCLE', 'not exactly once'];
        yield 'a required example missing from both archives' => ['missing-example', 1, 'FAIL', 'RP-FILES', 'git omits required files'];
        yield 'the verification profile missing from both archives' => ['missing-profile', 1, 'FAIL', 'RP-FILES', 'omits required files'];
        yield 'a release-facing file whose git archive bytes differ from the tree' => ['git-archive-differs', 1, 'FAIL', 'RP-DIST', 'git contents do not match the selected commit: README.md'];
        yield 'a release-facing file whose composer archive bytes differ from the tree' => ['composer-archive-differs', 1, 'FAIL', 'RP-DIST', 'composer contents do not match the selected commit: README.md'];
        yield 'a prohibited development path in the archive' => ['prohibited-path', 1, 'FAIL', 'RP-DIST', 'unexpected archive path: tests'];
        yield 'private key material in a shipped file' => ['private-key', 1, 'FAIL', 'RP-DIST', 'private key material: llms.txt'];
        yield 'a profile that records a result' => ['profile-result', 1, 'FAIL', 'PROFILE', 'declares a result or an exemption'];
    }

    #[DataProvider('specimens')]
    public function testTheCommandNeverReachesAPassWithoutSemanticEvidence(string $case, int $exit, string $result, string $failing, string $reason): void
    {
        $workspace = sys_get_temp_dir() . '/pp-rav-cli-' . bin2hex(random_bytes(8));
        $repo = $workspace . '/repo';
        $bin = $workspace . '/bin';
        $temporary = $workspace . '/temp';
        $environment = ['PATH=' . $bin . PATH_SEPARATOR . (getenv('PATH') ?: '/usr/bin:/bin'), 'HOME=' . $workspace, 'TMPDIR=' . $temporary, 'GIT_CONFIG_NOSYSTEM=1', 'GIT_CONFIG_GLOBAL=/dev/null'];
        self::assertTrue(mkdir($repo, 0700, true));
        try {
            self::assertTrue(mkdir($bin, 0700) && mkdir($temporary, 0700));
            $sha = self::buildRepository($repo, $environment, $case);
            self::createComposer($bin . '/composer', $case);

            $options = [];
            if ($case === 'qualified-source') {
                self::assertTrue(mkdir($workspace . '/records', 0700));
                self::assertNotFalse(file_put_contents($workspace . '/records/other.json', json_encode(['package' => 'maatify/php-persistence', 'target' => '1.1.0', 'sha' => str_repeat('2', 40)], JSON_THROW_ON_ERROR)));
                $options[] = '--record-source=' . $workspace . '/records';
            }

            [$status, $output, $error] = execute(['env', '-i', ...$environment, PHP_BINARY, '-d', 'sys_temp_dir=' . $temporary, $repo . '/scripts/release-artifact.php', '--target=1.1.0', '--sha=' . $sha, ...$options], [], $repo, 60);

            self::assertSame($exit, $status, $output . $error);
            self::assertStringContainsString('RAV RESULT ' . $result . ' target=1.1.0', $output);
            self::assertStringNotContainsString('RAV RESULT RAV PASS', $output, 'No production adapter exists that can accept a record.');
            self::assertSame([], glob($temporary . '/pp-release-*') ?: [], 'The verification workspace is cleaned up.');
            if ($failing === '') {
                if ($reason !== '') {
                    self::assertStringContainsString($reason, $output);
                }
                foreach (self::MECHANICAL as $identifier) {
                    self::assertStringContainsString("RAV A $identifier PASS\n", $output);
                }
                self::assertStringContainsString('RAV B NOT QUALIFIED', $output);
                self::assertMatchesRegularExpression('/^RAV EVIDENCE .*"files":\{"git":\{.*"README.md":"[0-9a-f]{64}".*\},"composer":\{.*"README.md":"[0-9a-f]{64}"/m', $output, 'The evidence keeps the raw hash of every file of both archives.');
            } else {
                self::assertMatchesRegularExpression('/^RAV ' . ($failing === 'PROFILE' ? '' : 'A ') . preg_quote($failing, '/') . ' FAIL.*' . preg_quote($reason, '/') . '/m', $output);
            }
        } finally {
            [$cleanup] = execute(['rm', '-rf', '--', $workspace]);
            self::assertSame(0, $cleanup);
        }
    }

    public function testTheCommandRejectsAnInexactTargetAndAnIncompleteInvocation(): void
    {
        $root = dirname(__DIR__, 2);

        foreach ([['--target=^1.1.0', '--sha=' . str_repeat('1', 40)], ['--target=1.1.0'], ['--sha=' . str_repeat('1', 40)], ['--target=1.1.0', '--sha=abc'], ['--target=1.1.0', '--sha=' . str_repeat('1', 40), '--unknown']] as $arguments) {
            [$status] = execute([PHP_BINARY, $root . '/scripts/release-artifact.php', ...$arguments], [], $root, 20);
            self::assertSame(EXIT_USAGE, $status, implode(' ', $arguments));
        }
    }

    /** @param list<string> $environment */
    private static function git(string $repo, array $environment, string ...$arguments): string
    {
        [$status, $output, $error] = execute(['env', '-i', ...$environment, 'git', ...array_values($arguments)], [], $repo, 20);
        self::assertSame(0, $status, $error);

        return trim($output);
    }

    /** @param list<string> $environment */
    private static function buildRepository(string $repo, array $environment, string $case): string
    {
        $root = dirname(__DIR__, 2);
        $documents = Fixture::DOCUMENTS;
        $documents['README.md'] = match ($case) {
            'wrong-target' => str_replace('Stable `1.1.0`', 'Stable `1.0.0`', $documents['README.md']),
            'competing-install' => $documents['README.md'] . "\ncomposer require maatify/php-persistence:1.1.0\n",
            'git-archive-differs' => $documents['README.md'] . "\nRevision: \$Format:%H\$\n",
            default => $documents['README.md'],
        };
        if ($case === 'dated-heading') {
            $documents['CHANGELOG.md'] = str_replace('## [1.1.0]', '## [1.1.0] - 2026-12-01', $documents['CHANGELOG.md']);
        }
        if ($case === 'no-lifecycle') {
            $documents['SECURITY.md'] = "# Security Policy\n\nThe support line `1.x` is supported.\n";
        }
        $profile = Fixture::profile();
        $profile['reviewFiles'] = ['README.md', 'CHANGELOG.md', 'SECURITY.md', 'docs/release/verification-profile.json'];
        $profileJson = json_encode($profile, JSON_THROW_ON_ERROR);
        if ($case === 'profile-result') {
            $profileJson = substr($profileJson, 0, -1) . ',"result":"PASS"}';
        }
        $contents = $documents + ['src/Fixture.php' => "<?php\n", 'docs/release/verification-profile.json' => $profileJson];
        $files = [...RELEASE_FILES, 'src/Fixture.php'];
        if ($case === 'missing-example') {
            $files = array_values(array_diff($files, ['examples/transaction_attempt_usage.php']));
        }
        if ($case === 'missing-profile') {
            $files = array_values(array_diff($files, ['docs/release/verification-profile.json']));
        }
        if ($case === 'prohibited-path') {
            $files[] = 'tests/Leaked.php';
            $contents['tests/Leaked.php'] = "<?php\n";
        }
        if ($case === 'private-key') {
            $contents['llms.txt'] = "-----BEGIN PRIVATE KEY-----\nfixture\n";
        }
        $tracked = [...$files, 'scripts/release-artifact.php', 'scripts/release-verification.php', 'scripts/integration-support.php', 'scripts/Tooling/autoload.php', 'scripts/Tooling/IntegrationInterrupted.php', 'scripts/Tooling/IntegrationResidueShadow.php', 'scripts/Tooling/OrchestrationBudget.php', 'scripts/Tooling/ReleaseObligationFailure.php'];
        foreach ($tracked as $file) {
            $destination = $repo . '/' . $file;
            if (!is_dir(dirname($destination))) {
                self::assertTrue(mkdir(dirname($destination), 0700, true));
            }
            if (isset($contents[$file])) {
                self::assertNotFalse(file_put_contents($destination, $contents[$file]));
            } else {
                self::assertTrue(copy($root . '/' . $file, $destination));
            }
        }
        self::assertNotFalse(file_put_contents($repo . '/.gitattributes', "/scripts export-ignore\n/.gitattributes export-ignore\n" . ($case === 'git-archive-differs' ? "README.md export-subst\n" : '')));
        self::git($repo, $environment, 'init', '--quiet');
        self::git($repo, $environment, 'add', '--', '.gitattributes', ...$tracked);
        self::git($repo, $environment, '-c', 'user.name=RAV Fixture', '-c', 'user.email=rav@example.invalid', 'commit', '-qm', 'Fixture');

        return self::git($repo, $environment, 'rev-parse', 'HEAD');
    }

    /** A stand-in for `composer archive`: a git archive of the same commit, optionally altered after extraction. */
    private static function createComposer(string $path, string $case): void
    {
        $script = <<<'PHP_SCRIPT'
$directory = null;
$name = null;
foreach ($argv as $argument) {
    if (str_starts_with($argument, '--dir=')) {
        $directory = substr($argument, 6);
    } elseif (str_starts_with($argument, '--file=')) {
        $name = substr($argument, 7);
    }
}
if (($argv[1] ?? '') !== 'archive' || $directory === null || $name === null) {
    exit(8);
}
$target = $directory . '/' . $name . '.tar';
passthru('git archive --format=tar --output=' . escapeshellarg($target) . ' HEAD', $status);
if ($status === 0 && $case === 'composer-archive-differs') {
    $scratch = $directory . '/composer-alter';
    mkdir($scratch);
    passthru('tar -xf ' . escapeshellarg($target) . ' -C ' . escapeshellarg($scratch));
    file_put_contents($scratch . '/README.md', 'altered');
    passthru('cd ' . escapeshellarg($scratch) . ' && find . -type f | sed "s|^[.]/||" | sort | tar -cf ' . escapeshellarg($target) . ' -T -');
    passthru('rm -rf ' . escapeshellarg($scratch));
}
exit($status);
PHP_SCRIPT;
        self::assertNotFalse(file_put_contents($path, "#!/usr/bin/env php\n<?php\n\$case = " . var_export($case, true) . ";\n" . $script));
        self::assertTrue(chmod($path, 0700));
    }
}
