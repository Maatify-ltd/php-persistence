<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression;

use PHPUnit\Framework\TestCase;

/**
 * CI dependency resolution (CI Workflow Standard §6). The latest-compatible
 * graph is resolved against the effective actual PHP platform, so
 * `config.platform.php` (the declared technical minimum, Composer Package
 * Standard §23.3) never masks a newer compatible dependency. The lowest graph
 * is resolved against that declared minimum. Both run in the disposable CI
 * workspace and this repository tracks no lock file. A fake Composer records
 * the exact invocations; nothing is resolved or installed.
 */
final class DependencyResolutionPolicyTest extends TestCase
{
    private const SCRIPT = 'scripts/resolve-dependencies.sh';

    private string $workspace = '';

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir() . '/pp-resolve-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->workspace . '/bin', 0777, true));
        file_put_contents($this->workspace . '/bin/composer', "#!/bin/sh\necho \"\$*\" >> \"\$RESOLVE_TEST_LOG\"\n");
        chmod($this->workspace . '/bin/composer', 0755);
    }

    protected function tearDown(): void
    {
        self::process(['rm', '-rf', '--', $this->workspace]);
    }

    public function testLatestResolvesAgainstTheEffectiveActualPlatform(): void
    {
        [$status, $calls] = $this->resolve('latest');

        self::assertSame(0, $status);
        self::assertSame([
            'config --unset platform.php',
            'update --prefer-stable --no-interaction --no-progress',
        ], $calls, 'the declared minimum platform is unset before the latest graph is resolved');
    }

    public function testLowestResolvesAgainstTheDeclaredTechnicalMinimum(): void
    {
        [$status, $calls] = $this->resolve('lowest');

        self::assertSame(0, $status);
        self::assertSame(['update --prefer-lowest --prefer-stable --no-interaction --no-progress'], $calls, 'config.platform.php stays in force for the lowest graph');
    }

    public function testUnknownModeIsRefusedWithoutRunningComposer(): void
    {
        [$status, $calls] = $this->resolve('newest');

        self::assertSame(2, $status);
        self::assertSame([], $calls);
    }

    public function testResolutionFailureFailsTheScript(): void
    {
        file_put_contents($this->workspace . '/bin/composer', "#!/bin/sh\nexit 2\n");

        [$status] = $this->resolve('latest');

        self::assertSame(2, $status, 'a failed resolution is never swallowed');
    }

    public function testWorkflowResolvesOnlyThroughTheScript(): void
    {
        $workflow = (string) file_get_contents(self::root() . '/.github/workflows/ci.yml');

        self::assertDoesNotMatchRegularExpression('/composer update/', $workflow, 'no job resolves around the policy script');
        self::assertSame(4, substr_count($workflow, 'bash scripts/resolve-dependencies.sh latest'), 'static, integration, examples and the exploratory cell resolve the latest graph');
        self::assertStringContainsString('bash scripts/resolve-dependencies.sh "$DEPENDENCIES"', $workflow, 'the Compat matrix resolves latest and lowest');
        self::assertSame(1, substr_count($workflow, 'DEPENDENCIES: ${{ matrix.dependencies }}'));
        self::assertDoesNotMatchRegularExpression('/\|\|\s*true|continue-on-error|allow-failure/', $workflow);
    }

    public function testTheManifestKeepsTheDeclaredTechnicalMinimumPlatform(): void
    {
        $manifest = json_decode((string) file_get_contents(self::root() . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $config = is_array($manifest) ? ($manifest['config'] ?? null) : null;
        $platform = is_array($config) ? ($config['platform'] ?? null) : null;
        $platform = is_array($platform) ? ($platform['php'] ?? null) : null;

        self::assertSame('8.4.27', $platform, 'the committed manifest is not rewritten; CI unsets the platform only in its disposable workspace');
    }

    /** @return array{int, list<string>} */
    private function resolve(string $mode): array
    {
        $log = $this->workspace . '/calls.log';
        [$status] = self::process(
            ['bash', self::root() . '/' . self::SCRIPT, $mode],
            ['PATH' => $this->workspace . '/bin:' . getenv('PATH'), 'RESOLVE_TEST_LOG' => $log],
        );

        return [$status, is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : []];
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
