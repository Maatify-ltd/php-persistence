<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The historical archive check guard (CI Workflow Standard §2.5) fails before
 * the verifier runs unless the separate checkout is the exact tag at its
 * qualified SHA, unmodified. The PHP floor check rejects every patch below the
 * pinned Composer Package Standard §15.1.1 floor. Fixtures are test-owned Git
 * repositories; no network, live release document or local release tag of
 * this repository is used.
 */
final class HistoricalReleaseGuardTest extends TestCase
{
    private string $workspace = '';

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir() . '/pp-guard-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->workspace));
    }

    protected function tearDown(): void
    {
        self::process(['rm', '-rf', '--', $this->workspace]);
    }

    public function testQualifiedCheckoutReachesTheVerifier(): void
    {
        [$checkout, $qualified] = $this->publishedCheckout();

        [$status, , $errors] = $this->guard($checkout, 'refs/tags/v1.2.3', $qualified);

        self::assertSame(0, $status, $errors);
        self::assertFileExists($this->marker());
    }

    /** @return iterable<string, array{string, string}> */
    public static function brokenReferences(): iterable
    {
        yield 'missing tag' => ['missing-tag', 'refs/tags/v1.2.3 does not exist'];
        yield 'tag moved to another commit' => ['retargeted-tag', 'resolves to'];
        yield 'checkout at another commit' => ['wrong-checkout', 'is not at the qualified'];
        yield 'modified tracked file' => ['modified-file', 'local changes'];
        yield 'extra untracked file' => ['untracked-file', 'local changes'];
        yield 'ignored build output' => ['ignored-file', 'local changes'];
        yield 'modified file hidden from Git status' => ['assume-unchanged', 'differs from the qualified blob'];
    }

    #[DataProvider('brokenReferences')]
    public function testBrokenReferenceFailsBeforeTheVerifier(string $breakage, string $reason): void
    {
        [$checkout, $qualified, $later] = $this->publishedCheckout();
        $git = static fn(string ...$arguments): array => self::process(['git', '-C', $checkout, ...array_values($arguments)]);
        match ($breakage) {
            'missing-tag' => $git('tag', '-d', 'v1.2.3'),
            'retargeted-tag' => $git('tag', '-f', 'v1.2.3', $later),
            'wrong-checkout' => $git('checkout', '--quiet', '--detach', $later),
            'modified-file' => file_put_contents($checkout . '/README.md', "changed\n"),
            'untracked-file' => file_put_contents($checkout . '/extra.txt', "extra\n"),
            'ignored-file' => file_put_contents($checkout . '/build.log', "ignored\n"),
            'assume-unchanged' => [$git('update-index', '--assume-unchanged', 'README.md'), file_put_contents($checkout . '/README.md', "hidden\n")],
            default => self::fail('Unknown breakage ' . $breakage),
        };

        [$status, , $errors] = $this->guard($checkout, 'refs/tags/v1.2.3', $qualified);

        self::assertSame(1, $status, $errors);
        self::assertStringContainsString('Historical reference guard failed', $errors);
        self::assertStringContainsString($reason, $errors);
        self::assertFileDoesNotExist($this->marker(), 'the verifier never ran');
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function gitFailures(): iterable
    {
        // Each Git producer fails alone, with a valid tag and HEAD; empty output must never pass.
        yield 'work tree root query fails' => ['rev-parse --show-toplevel', false, 'cannot determine the Git work tree root'];
        yield 'checked-out commit query fails' => ['rev-parse --verify HEAD^{commit}', false, 'cannot resolve the checked-out commit'];
        yield 'status fails with empty output' => ['status --porcelain', false, 'cannot read the checkout status'];
        yield 'tree listing fails with empty output' => ['ls-tree -r -z', false, 'cannot list the qualified tree'];
        yield 'tree listing fails after partial output' => ['ls-tree -r -z', true, 'cannot list the qualified tree'];
        yield 'blob hashing fails' => ['hash-object --no-filters', false, 'cannot hash'];
    }

    #[DataProvider('gitFailures')]
    public function testFailedGitCommandFailsBeforeTheVerifier(string $command, bool $afterOutput, string $reason): void
    {
        [$checkout, $qualified] = $this->publishedCheckout();
        $bin = $this->workspace . '/bin';
        mkdir($bin);
        file_put_contents($bin . '/git', <<<'SH'
            #!/bin/sh
            case " $* " in
              *" $GUARD_TEST_FAIL "*)
                if [ "$GUARD_TEST_AFTER_OUTPUT" = 1 ]; then "$GUARD_TEST_REAL_GIT" "$@"; fi
                echo 'injected Git failure' >&2
                exit 128 ;;
            esac
            exec "$GUARD_TEST_REAL_GIT" "$@"
            SH);
        chmod($bin . '/git', 0755);
        $realGit = trim((string) shell_exec('command -v git'));
        self::assertNotSame('', $realGit);

        [$status, , $errors] = $this->guard($checkout, 'refs/tags/v1.2.3', $qualified, [
            'PATH' => $bin . ':' . getenv('PATH'),
            'GUARD_TEST_REAL_GIT' => $realGit,
            'GUARD_TEST_FAIL' => $command,
            'GUARD_TEST_AFTER_OUTPUT' => $afterOutput ? '1' : '0',
        ]);

        self::assertSame(1, $status, $errors);
        self::assertStringContainsString('injected Git failure', $errors, 'the injected command was reached');
        self::assertStringContainsString($reason, $errors);
        self::assertFileDoesNotExist($this->marker(), 'the verifier never ran');
    }

    /** A real corrupt index makes Git status fail with empty output; the verifier must not run. */
    public function testCorruptIndexFailsBeforeTheVerifier(): void
    {
        [$checkout, $qualified] = $this->publishedCheckout();
        file_put_contents($checkout . '/.git/index', 'not an index');

        [$status, , $errors] = $this->guard($checkout, 'refs/tags/v1.2.3', $qualified);

        self::assertSame(1, $status, $errors);
        self::assertStringContainsString('cannot read the checkout status', $errors);
        self::assertFileDoesNotExist($this->marker());
    }

    /** @return iterable<string, array{list<string>}> */
    public static function invalidInvocations(): iterable
    {
        yield 'branch instead of a tag' => [['--ref=refs/heads/main']];
        yield 'abbreviated SHA' => [['--sha=abc1234']];
        yield 'no verifier command' => [['--no-command']];
    }

    /** @param list<string> $override */
    #[DataProvider('invalidInvocations')]
    public function testInvalidInvocationIsRefused(array $override): void
    {
        [$checkout, $qualified] = $this->publishedCheckout();
        $arguments = ['--checkout=' . $checkout, '--ref=refs/tags/v1.2.3', '--sha=' . $qualified];
        foreach ($override as $option) {
            if ($option !== '--no-command') {
                $arguments[(int) str_starts_with($option, '--sha=') + 1] = $option;
            }
        }
        $command = in_array('--no-command', $override, true) ? [] : ['--', 'touch', $this->marker()];

        [$status] = self::process(['bash', self::root() . '/scripts/historical-release-guard.sh', ...$arguments, ...$command]);

        self::assertSame(2, $status);
        self::assertFileDoesNotExist($this->marker());
    }

    /** @return iterable<string, array{string, string, string, int}> */
    public static function floorCases(): iterable
    {
        yield '8.4 below the floor' => ['8.4', '8.4.27', '80427', 1];
        yield '8.4 at the floor' => ['8.4', '8.4.28', '80428', 0];
        yield '8.5 below the floor' => ['8.5', '8.5.12', '80512', 1];
        yield '8.5 at the floor' => ['8.5', '8.5.13', '80513', 0];
        yield '8.6 without a canonical floor' => ['8.6', '8.6.0', '80600', 0];
        yield 'another minor than requested' => ['8.4', '8.5.13', '80513', 1];
        yield 'prerelease' => ['8.4', '8.4.28-dev', '80428', 1];
        yield 'invalid version id' => ['8.4', '8.4.30', '8043', 1];
    }

    #[DataProvider('floorCases')]
    public function testSetupActionFloorCheckFollowsTheComposerStandard(string $minor, string $version, string $versionId, int $expected): void
    {
        [$status, $output, $errors] = self::process(['bash', self::root() . '/.github/actions/setup-php-composer/check-php-floor.sh', $minor, $version, $versionId]);

        self::assertSame($expected, $status, $errors);
        if ($minor === '8.6') {
            self::assertStringContainsString('has no canonical security patch floor', $output, 'no numeric floor is reported as passed');
            self::assertStringNotContainsString('meets the security patch floor', $output);
        }
    }

    public function testFloorCheckMatchesThePinnedComposerStandard(): void
    {
        $standard = (string) file_get_contents(self::root() . '/docs/php-engineering-standards/standards/packages/COMPOSER_PACKAGE_STANDARD.md');
        $check = (string) file_get_contents(self::root() . '/.github/actions/setup-php-composer/check-php-floor.sh');

        self::assertStringContainsString('| 8.4 | 8.4.28 | 8.4.0 through 8.4.27 |', $standard);
        self::assertStringContainsString('| 8.5 | 8.5.13 | 8.5.0 through 8.5.12 |', $standard);
        self::assertStringContainsString('8.4) floor=80428 ;;', $check);
        self::assertStringContainsString('8.5) floor=80513 ;;', $check);
    }

    /**
     * A published repository with a later commit, cloned into a separate
     * checkout at the tag.
     *
     * @return array{string, string, string}
     */
    private function publishedCheckout(): array
    {
        $origin = $this->workspace . '/origin';
        mkdir($origin);
        $git = static fn(string ...$arguments): array => self::process(['git', '-C', $origin, '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', '-c', 'commit.gpgsign=false', '-c', 'tag.gpgsign=false', ...array_values($arguments)]);
        $git('init', '--quiet');
        file_put_contents($origin . '/README.md', "# Fixture v1.2.3\n");
        file_put_contents($origin . '/.gitignore', "*.log\n");
        file_put_contents($origin . '/run.sh', "#!/bin/sh\n");
        chmod($origin . '/run.sh', 0755);
        $git('add', '-A');
        $git('commit', '--quiet', '-m', 'Release');
        $git('tag', 'v1.2.3');
        $qualified = trim(self::process(['git', '-C', $origin, 'rev-parse', 'HEAD'])[1]);
        file_put_contents($origin . '/README.md', "# Fixture next\n");
        $git('commit', '--quiet', '-am', 'Later');
        $later = trim(self::process(['git', '-C', $origin, 'rev-parse', 'HEAD'])[1]);

        $checkout = $this->workspace . '/published';
        [$status, , $errors] = self::process(['git', 'clone', '--quiet', '--branch', 'v1.2.3', $origin, $checkout]);
        self::assertSame(0, $status, $errors);

        return [$checkout, $qualified, $later];
    }

    /**
     * @param array<string, string> $environment
     * @return array{int, string, string}
     */
    private function guard(string $checkout, string $ref, string $sha, array $environment = []): array
    {
        return self::process([
            'bash',
            self::root() . '/scripts/historical-release-guard.sh',
            '--checkout=' . $checkout,
            '--ref=' . $ref,
            '--sha=' . $sha,
            '--',
            'touch',
            $this->marker(),
        ], $environment);
    }

    private function marker(): string
    {
        return $this->workspace . '/verifier-ran';
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment Added to the inherited environment.
     * @return array{int, string, string}
     */
    private static function process(array $command, array $environment = []): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment === [] ? null : [...getenv(), ...$environment]);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }
}
