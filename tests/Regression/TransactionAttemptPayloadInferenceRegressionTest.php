<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression;

use PHPUnit\Framework\TestCase;

/**
 * Negative proof of the payload type contract of PdoTransactionAttempt::runWithDecision().
 * The positive direction is the PHPStan analysis of
 * tests/StaticAnalysis/TransactionAttemptPayloadInference.php, which fails when the
 * inference is lost. Here PHPStan analyses a fixture that declares a payload type the
 * command does not carry and must report a mismatch against the exact inferred type, so
 * the inference is neither mixed nor ignored. The configuration, level and rules are the
 * repository's own.
 */
final class TransactionAttemptPayloadInferenceRegressionTest extends TestCase
{
    private string $workspace = '';

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir() . '/pp-infer-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->workspace));
    }

    protected function tearDown(): void
    {
        self::process(['rm', '-rf', '--', $this->workspace]);
    }

    public function testAMismatchedPayloadTypeIsReportedAgainstTheInferredType(): void
    {
        $fixture = $this->workspace . '/Mismatch.php';
        file_put_contents($fixture, <<<'PHP'
            <?php

            declare(strict_types=1);

            use Maatify\PhpPersistence\Transaction\Command\TransactionDecisionCommand;
            use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt;

            function wrongScalar(PdoTransactionAttempt $attempt, PDO $pdo): string
            {
                return $attempt->runWithDecision($pdo, static fn(): TransactionDecisionCommand => TransactionDecisionCommand::apply(7));
            }

            function wrongDefault(PdoTransactionAttempt $attempt, PDO $pdo): int
            {
                return $attempt->runWithDecision($pdo, static fn(): TransactionDecisionCommand => TransactionDecisionCommand::discard());
            }
            PHP);

        [$status, $output] = self::process([
            PHP_BINARY,
            self::root() . '/vendor/bin/phpstan',
            'analyse',
            '--no-progress',
            '--error-format=raw',
            '--configuration=' . self::root() . '/phpstan.neon',
            '--autoload-file=' . self::root() . '/vendor/autoload.php',
            $fixture,
        ]);

        self::assertSame(1, $status, $output);
        self::assertStringContainsString('should return string but returns int', $output, 'the scalar payload is inferred as int');
        self::assertStringContainsString('should return int but returns null', $output, 'the default payload is inferred as null');
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param list<string> $command
     * @return array{int, string}
     */
    private static function process(array $command): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out];
    }
}
