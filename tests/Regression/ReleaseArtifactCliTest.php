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
 * documentation and no local release tag. The command records the mechanical components and the raw archive facts
 * only: no semantic verdict is read or simulated, and it never reports a final RAV result.
 */
final class ReleaseArtifactCliTest extends TestCase
{
    private const MECHANICAL = ['RP-MANIFEST', 'RP-FILES', 'RP-DIST', 'RP-ID-TARGET', 'RP-INSTALL', 'RP-CL-STRUCT', 'RP-SEC-LIFECYCLE'];

    /** @return iterable<string, array{string, int, string, string}> */
    public static function specimens(): iterable
    {
        yield 'the qualified presentation passes every mechanical component' => ['qualified', 0, '', ''];
        yield 'a wrong exact target in the identity line' => ['wrong-target', 1, 'RP-ID-TARGET', 'not exactly once'];
        yield 'the declared install line repeated' => ['repeated-install', 1, 'RP-INSTALL', 'not exactly once'];
        yield 'a dated target heading' => ['dated-heading', 1, 'RP-CL-STRUCT', 'carrier'];
        yield 'a missing lifecycle line' => ['no-lifecycle', 1, 'RP-SEC-LIFECYCLE', 'not exactly once'];
        yield 'a required example missing from both archives' => ['missing-example', 1, 'RP-FILES', 'git omits required files'];
        yield 'a release-facing file whose git archive bytes differ from the tree' => ['git-archive-differs', 1, 'RP-DIST', 'git contents do not match the selected commit: README.md'];
        yield 'a release-facing file whose composer archive bytes differ from the tree' => ['composer-archive-differs', 1, 'RP-DIST', 'composer contents do not match the selected commit: README.md'];
        yield 'a prohibited development path in the archive' => ['prohibited-path', 1, 'RP-DIST', 'unexpected archive path: tests'];
        yield 'the pinned Standards copy in the archive' => ['governance-standards', 1, 'RP-DIST', 'unexpected archive path: docs/php-engineering-standards'];
        yield 'agent instructions in the archive' => ['governance-agents', 1, 'RP-DIST', 'unexpected archive path: AGENTS.md'];
        yield 'private key material in a shipped file' => ['private-key', 1, 'RP-DIST', 'private key material: llms.txt'];
    }

    #[DataProvider('specimens')]
    public function testTheCommandRecordsTheMechanicalComponentsAndNothingSemantic(string $case, int $exit, string $failing, string $reason): void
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

            [$status, $output, $error] = execute(['env', '-i', ...$environment, PHP_BINARY, '-d', 'sys_temp_dir=' . $temporary, $repo . '/scripts/release-artifact.php', '--target=1.1.0', '--sha=' . $sha], [], $repo, 60);

            self::assertSame($exit, $status, $output . $error);
            self::assertStringContainsString('RAV MECHANICAL ' . ($exit === 0 ? 'PASS' : 'FAIL') . ' target=1.1.0', $output);
            self::assertStringNotContainsString('RAV RESULT', $output, 'No final RAV result is reported by the command.');
            self::assertStringNotContainsString('RAV B', $output, 'No semantic verdict is read or reported.');
            self::assertSame([], glob($temporary . '/pp-release-*') ?: [], 'The verification workspace is cleaned up.');
            $evidence = self::evidence($output);
            self::assertSame(
                ['package' => 'maatify/php-persistence', 'target' => '1.1.0', 'sha' => $sha, 'tree' => self::git($repo, $environment, 'rev-parse', $sha . '^{tree}'), 'mechanical' => $exit === 0 ? 'PASS' : 'FAIL'],
                array_intersect_key($evidence, array_flip(['package', 'target', 'sha', 'tree', 'mechanical'])),
            );
            if ($failing === '') {
                foreach (self::MECHANICAL as $identifier) {
                    self::assertStringContainsString("RAV A $identifier PASS\n", $output);
                }
                foreach (['git', 'composer'] as $label) {
                    self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', self::nested($evidence, 'archives', $label));
                    self::assertSame(hash('sha256', (string) file_get_contents($repo . '/README.md')), self::nested($evidence, 'files', $label, 'README.md'), 'The raw hash of each file of both archives is retained.');
                }
            } else {
                self::assertMatchesRegularExpression('/^RAV A ' . preg_quote($failing, '/') . ' FAIL.*' . preg_quote($reason, '/') . '/m', $output);
            }
        } finally {
            [$cleanup] = execute(['rm', '-rf', '--', $workspace]);
            self::assertSame(0, $cleanup);
        }
    }

    public function testTheCommandRejectsAnInexactTargetAndAnIncompleteInvocation(): void
    {
        $root = dirname(__DIR__, 2);
        $sha = '--sha=' . str_repeat('1', 40);

        foreach ([['--target=^1.1.0', $sha], ['--target=1.1.0-rc.1', $sha], ['--target=1.1.0'], [$sha], ['--target=1.1.0', '--sha=abc'], ['--target=1.1.0', $sha, '--unknown'], ['--target=1.1.0', $sha, '--mechanical-only']] as $arguments) {
            [$status] = execute([PHP_BINARY, $root . '/scripts/release-artifact.php', ...$arguments], [], $root, 20);
            self::assertSame(EXIT_USAGE, $status, implode(' ', $arguments));
        }
    }

    /** @return array<string, mixed> */
    private static function evidence(string $output): array
    {
        foreach (explode("\n", $output) as $line) {
            if (str_starts_with($line, 'RAV EVIDENCE ')) {
                $decoded = json_decode(substr($line, strlen('RAV EVIDENCE ')), true, 16, JSON_THROW_ON_ERROR);
                self::assertIsArray($decoded);
                $typed = [];
                foreach ($decoded as $key => $value) {
                    self::assertIsString($key);
                    $typed[$key] = $value;
                }

                return $typed;
            }
        }
        self::fail('The command printed no evidence line.');
    }

    /** @param array<string, mixed> $evidence */
    private static function nested(array $evidence, string ...$path): string
    {
        $node = $evidence;
        foreach ($path as $key) {
            self::assertIsArray($node);
            self::assertArrayHasKey($key, $node);
            $node = $node[$key];
        }
        self::assertIsString($node);

        return $node;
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
            'repeated-install' => $documents['README.md'] . "\ncomposer require maatify/php-persistence:1.1.0\n",
            'git-archive-differs' => $documents['README.md'] . "\nRevision: \$Format:%H\$\n",
            default => $documents['README.md'],
        };
        if ($case === 'dated-heading') {
            $documents['CHANGELOG.md'] = str_replace('## [1.1.0]', '## [1.1.0] - 2026-12-01', $documents['CHANGELOG.md']);
        }
        if ($case === 'no-lifecycle') {
            $documents['SECURITY.md'] = "# Security Policy\n\nThe support line `1.x` is supported.\n";
        }
        $contents = $documents + ['src/Fixture.php' => "<?php\n"];
        $files = [...RELEASE_FILES, 'src/Fixture.php'];
        if ($case === 'missing-example') {
            $files = array_values(array_diff($files, ['examples/transaction_attempt_usage.php']));
        }
        if ($case === 'prohibited-path') {
            $files[] = 'tests/Leaked.php';
            $contents['tests/Leaked.php'] = "<?php\n";
        }
        if ($case === 'governance-standards') {
            $files[] = 'docs/php-engineering-standards/STANDARDS_MANIFEST.md';
            $contents['docs/php-engineering-standards/STANDARDS_MANIFEST.md'] = "# Manifest\n";
        }
        if ($case === 'governance-agents') {
            $files[] = 'AGENTS.md';
            $contents['AGENTS.md'] = "# Repository Instructions\n";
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
