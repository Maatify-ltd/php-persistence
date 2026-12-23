<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The interpreter gate of the shared PHP setup action (CI Workflow Standard
 * §7.1). It proves that the actual interpreter is a stable release of the
 * requested minor before any package check, records the tested patch and the
 * outcome, and fails closed when the interpreter cannot be determined. The
 * patch is not a security condition, and Composer eligibility (require.php) is
 * a separate contract that is not tested here. No interpreter other than the
 * running one is executed: the gate receives the version as arguments.
 */
final class PhpInterpreterGateTest extends TestCase
{
    private const GATE = '.github/actions/setup-php-composer/verify-php-interpreter.sh';

    /** @return iterable<string, array{string, string, string, int}> */
    public static function gateCases(): iterable
    {
        yield '8.4 first stable patch' => ['8.4', '8.4.0', '80400', 0];
        yield '8.4 later patch' => ['8.4', '8.4.28', '80428', 0];
        yield '8.5 single-digit patch' => ['8.5', '8.5.9', '80509', 0];
        yield '8.6 first stable patch' => ['8.6', '8.6.0', '80600', 0];
        yield 'another minor than requested' => ['8.4', '8.5.13', '80513', 1];
        yield 'development build' => ['8.6', '8.6.0-dev', '80600', 1];
        yield 'release candidate' => ['8.6', '8.6.0RC1', '80600', 1];
        yield 'unknown version' => ['8.4', '', '80428', 1];
        yield 'missing patch' => ['8.4', '8.4', '80400', 1];
        yield 'malformed version id' => ['8.4', '8.4.30', '8043', 1];
        yield 'unknown version id' => ['8.4', '8.4.30', '', 1];
        yield 'version id of another patch' => ['8.4', '8.4.30', '80429', 1];
        yield 'empty requested minor' => ['', '8.4.30', '80430', 1];
        yield 'pattern as requested minor' => ['8.*', '8.4.30', '80430', 1];
    }

    #[DataProvider('gateCases')]
    public function testGateAcceptsOnlyADeterminedStableReleaseOfTheRequestedMinor(string $minor, string $version, string $versionId, int $expected): void
    {
        [$status, $output, $errors] = self::process([$minor, $version, $versionId]);

        self::assertSame($expected, $status, $errors . $output);
        if ($expected === 0) {
            self::assertStringContainsString("PHP $version (PHP_VERSION_ID $versionId)", $output, 'the actual patch is recorded');
            self::assertStringContainsString('outcome=PASS', $output);
        } else {
            self::assertStringContainsString('outcome=FAIL', $errors, 'a refusal records the gate outcome');
        }
    }

    public function testMissingArgumentsFailClosed(): void
    {
        [$status] = self::process(['8.4', '8.4.30']);

        self::assertSame(2, $status);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private static function process(array $arguments): array
    {
        $process = proc_open(['bash', dirname(__DIR__, 2) . '/' . self::GATE, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }
}
