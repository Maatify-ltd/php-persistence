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
 * and RAV PASS only for a test-owned acceptance entry that is complete and bound to the candidate: that case proves
 * the binding checks, not a real review. No Lead verdict is ever evaluated here.
 */
final class ReleaseArtifactCliTest extends TestCase
{
    private const MECHANICAL = ['RP-MANIFEST', 'RP-FILES', 'RP-DIST', 'RP-ID-TARGET', 'RP-INSTALL', 'RP-CL-STRUCT', 'RP-SEC-LIFECYCLE'];

    /** @return iterable<string, array{string, int, string, string, string}> */
    public static function specimens(): iterable
    {
        yield 'the qualified presentation without an acceptance is NOT QUALIFIED' => ['qualified', RELEASE_EXIT_NOT_QUALIFIED, 'NOT QUALIFIED', '', 'no entry claims'];
        yield 'a complete acceptance bound to the candidate passes' => ['accepted', 0, 'RAV PASS', '', ''];
        yield 'an acceptance that carries a FAIL verdict' => ['accepted-fail', RELEASE_EXIT_NOT_QUALIFIED, 'NOT QUALIFIED', '', 'RP-TIME-SCOPE is FAIL'];
        yield 'two acceptance entries for the same candidate' => ['accepted-twice', RELEASE_EXIT_NOT_QUALIFIED, 'NOT QUALIFIED', '', 'more than one entry claims'];
        yield 'an acceptance whose archive hash differs' => ['accepted-hash', RELEASE_EXIT_NOT_QUALIFIED, 'NOT QUALIFIED', '', 'an archive hash differs'];
        yield 'a wrong exact target in the identity line' => ['wrong-target', 1, 'FAIL', 'RP-ID-TARGET', 'not exactly once'];
        yield 'a competing install command beside the correct one' => ['competing-install', 1, 'FAIL', 'RP-INSTALL', 'not exactly once'];
        yield 'a dated target heading' => ['dated-heading', 1, 'FAIL', 'RP-CL-STRUCT', 'carrier'];
        yield 'a missing lifecycle line' => ['no-lifecycle', 1, 'FAIL', 'RP-SEC-LIFECYCLE', 'not exactly once'];
        yield 'a required example missing from both archives' => ['missing-example', 1, 'FAIL', 'RP-FILES', 'git omits required files'];
        yield 'a release-facing file whose git archive bytes differ from the tree' => ['git-archive-differs', 1, 'FAIL', 'RP-DIST', 'git contents do not match the selected commit: README.md'];
        yield 'a release-facing file whose composer archive bytes differ from the tree' => ['composer-archive-differs', 1, 'FAIL', 'RP-DIST', 'composer contents do not match the selected commit: README.md'];
        yield 'a prohibited development path in the archive' => ['prohibited-path', 1, 'FAIL', 'RP-DIST', 'unexpected archive path: tests'];
        yield 'private key material in a shipped file' => ['private-key', 1, 'FAIL', 'RP-DIST', 'private key material: llms.txt'];
        yield 'a mechanical failure is not overridden by a complete acceptance' => ['accepted-wrong-target', 1, 'FAIL', 'RP-ID-TARGET', 'not exactly once'];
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
            if (str_starts_with($case, 'accepted')) {
                $tree = self::git($repo, $environment, 'rev-parse', $sha . '^{tree}');
                $entries = [self::acceptance($repo, $sha, $tree, $case)];
                if ($case === 'accepted-twice') {
                    $entries[] = self::acceptance($repo, $sha, $tree, 'accepted-other-reference');
                }
                foreach ($entries as $index => $entry) {
                    self::assertNotFalse(file_put_contents($workspace . '/acceptance-' . $index . '.json', $entry));
                    $options[] = '--acceptance=' . $workspace . '/acceptance-' . $index . '.json';
                }
                self::assertNotFalse(file_put_contents($workspace . '/state.json', json_encode(Fixture::STATE, JSON_THROW_ON_ERROR)));
                $options[] = '--qualification-state=' . $workspace . '/state.json';
            }

            [$status, $output, $error] = execute(['env', '-i', ...$environment, PHP_BINARY, '-d', 'sys_temp_dir=' . $temporary, $repo . '/scripts/release-artifact.php', '--target=1.1.0', '--sha=' . $sha, ...$options], [], $repo, 60);

            self::assertSame($exit, $status, $output . $error);
            self::assertStringContainsString('RAV RESULT ' . $result . ' target=1.1.0', $output);
            self::assertSame([], glob($temporary . '/pp-release-*') ?: [], 'The verification workspace is cleaned up.');
            if ($failing === '') {
                if ($reason !== '') {
                    self::assertStringContainsString($reason, $output);
                }
                self::assertStringContainsString('RAV EVIDENCE ', $output);
                foreach (self::MECHANICAL as $identifier) {
                    self::assertStringContainsString("RAV A $identifier PASS\n", $output);
                }
                self::assertStringContainsString($exit === 0 ? 'RAV B PASS' : 'RAV B NOT QUALIFIED', $output);
                self::assertMatchesRegularExpression('/^RAV EVIDENCE .*"files":\{"git":\{.*"README.md":"[0-9a-f]{64}".*\},"composer":\{.*"README.md":"[0-9a-f]{64}"/m', $output, 'The evidence keeps the raw hash of every file of both archives.');
            } else {
                self::assertMatchesRegularExpression('/^RAV ' . ($failing === 'PROFILE' ? '' : 'A ') . preg_quote($failing, '/') . ' FAIL.*' . preg_quote($reason, '/') . '/m', $output);
            }
        } finally {
            [$cleanup] = execute(['rm', '-rf', '--', $workspace]);
            self::assertSame(0, $cleanup);
        }
    }

    public function testMechanicalOnlyModeRecordsNoSemanticVerdict(): void
    {
        foreach (['qualified' => [0, 'RAV MECHANICAL-ONLY PASS'], 'wrong-target' => [1, 'RAV MECHANICAL-ONLY FAIL']] as $case => [$exit, $line]) {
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

                [$status, $output, $error] = execute(['env', '-i', ...$environment, PHP_BINARY, '-d', 'sys_temp_dir=' . $temporary, $repo . '/scripts/release-artifact.php', '--target=1.1.0', '--sha=' . $sha, '--mechanical-only'], [], $repo, 60);

                self::assertSame($exit, $status, $output . $error);
                self::assertStringContainsString($line . ' target=1.1.0', $output);
                self::assertStringContainsString('no semantic verdict was evaluated', $output);
                self::assertStringNotContainsString('RAV RESULT', $output);
                self::assertStringNotContainsString('RAV B ', $output);
            } finally {
                [$cleanup] = execute(['rm', '-rf', '--', $workspace]);
                self::assertSame(0, $cleanup);
            }
        }
    }

    /** A test-owned acceptance entry, bound to the fixture candidate. It specimens the binding, never a review. */
    private static function acceptance(string $repo, string $sha, string $tree, string $case): string
    {
        $files = [];
        foreach (RELEASE_REVIEW_FILES as $path) {
            $hash = hash_file('sha256', $repo . '/' . $path);
            $files[] = ['path' => $path, 'gitSha256' => $case === 'accepted-hash' && $path === 'README.md' ? str_repeat('0', 64) : $hash, 'composerSha256' => $hash];
        }
        $verdicts = [];
        foreach (releaseSemanticIdentifiers() as $identifier) {
            $verdicts[$identifier] = ['verdict' => $case === 'accepted-fail' && $identifier === 'RP-TIME-SCOPE' ? 'FAIL' : 'PASS', 'location' => 'README.md', 'reason' => 'Test-owned specimen, not a review.'];
        }

        return json_encode([
            'package' => 'maatify/php-persistence',
            'target' => '1.1.0',
            'sha' => $sha,
            'tree' => $tree,
            'files' => $files,
            'qualificationState' => Fixture::STATE,
            'recordRef' => 'test-owned-specimen-' . $case,
            'recordSha256' => hash('sha256', $case),
            'verdicts' => $verdicts,
        ], JSON_THROW_ON_ERROR);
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
        if ($case === 'accepted-wrong-target') {
            $documents['README.md'] = str_replace('Stable `1.1.0`', 'Stable `1.0.0`', $documents['README.md']);
        }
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
