<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The interpreter security gate of the shared PHP setup action (CI Workflow
 * Standard §7.1). It checks the actual interpreter against the canonical floors
 * of the pinned PHP Runtime Security Standard §2 before any package check,
 * requires recorded official branch evidence for a minor without a numeric
 * floor, rejects every other minor, and records the policy snapshot it
 * qualified against. Composer eligibility (require.php) is a separate contract
 * and is not tested here. No vulnerable interpreter is executed: the gate
 * receives the version as arguments.
 */
final class PhpSecurityGateTest extends TestCase
{
    private const GATE = '.github/actions/setup-php-composer/check-php-floor.sh';
    private const EVIDENCE = '.github/actions/setup-php-composer/php-security-evidence.tsv';
    private const STANDARD = 'docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md';

    private string $workspace = '';

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir() . '/pp-gate-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->workspace));
    }

    protected function tearDown(): void
    {
        self::process(['rm', '-rf', '--', $this->workspace]);
    }

    /** @return iterable<string, array{string, string, string, int}> */
    public static function gateCases(): iterable
    {
        yield '8.4 below the floor' => ['8.4', '8.4.27', '80427', 1];
        yield '8.4 at the floor' => ['8.4', '8.4.28', '80428', 0];
        yield '8.4 above the floor' => ['8.4', '8.4.29', '80429', 0];
        yield '8.5 below the floor' => ['8.5', '8.5.12', '80512', 1];
        yield '8.5 at the floor' => ['8.5', '8.5.13', '80513', 0];
        yield '8.6 with recorded official evidence' => ['8.6', '8.6.0', '80600', 0];
        yield '8.6 later patch than the evidence' => ['8.6', '8.6.1', '80601', 0];
        yield 'a minor without a floor or evidence' => ['8.7', '8.7.0', '80700', 1];
        yield 'a minor outside the library scope' => ['8.3', '8.3.37', '80337', 1];
        yield 'a simulated end-of-life minor' => ['8.1', '8.1.0', '80100', 1];
        yield 'another minor than requested' => ['8.4', '8.5.13', '80513', 1];
        yield 'prerelease' => ['8.4', '8.4.28-dev', '80428', 1];
        yield 'invalid version id' => ['8.4', '8.4.30', '8043', 1];
        yield 'unknown version id' => ['8.4', '8.4.30', '', 1];
    }

    #[DataProvider('gateCases')]
    public function testGateFollowsThePinnedRuntimeSecurityStandard(string $minor, string $version, string $versionId, int $expected): void
    {
        [$status, $output, $errors] = self::process(['bash', self::root() . '/' . self::GATE, $minor, $version, $versionId]);

        self::assertSame($expected, $status, $errors . $output);
        if ($expected === 0) {
            self::assertStringContainsString('outcome=PASS', $output);
            self::assertStringContainsString('policy=std-php-runtime-security 1.0.0', $output, 'the qualified policy snapshot is recorded');
            self::assertStringContainsString('snapshot=' . self::pinnedCommit(), $output);
            self::assertStringContainsString("PHP $version", $output, 'the actual patch is recorded');
        } else {
            self::assertStringContainsString('outcome=FAIL', $errors, 'a refusal records the gate outcome');
        }
    }

    public function testMinorWithoutNumericFloorPassesOnlyOnRecordedEvidence(): void
    {
        [$status, $output] = self::process(['bash', self::root() . '/' . self::GATE, '8.6', '8.6.0', '80600']);

        self::assertSame(0, $status);
        self::assertStringContainsString('has no canonical security patch floor', $output);
        self::assertStringContainsString('official branch evidence', $output);
        self::assertStringNotContainsString('meets the security patch floor', $output, 'a floorless minor is never reported as meeting a floor');
        self::assertStringContainsString('https://www.php.net/releases/index.php?json&version=8.6', $output, 'the evidence source is recorded in the job output');
    }

    public function testMissingEvidenceFailsClosed(): void
    {
        $empty = $this->workspace . '/empty.tsv';
        file_put_contents($empty, "# no records\n");

        [$status, , $errors] = self::process(['bash', self::root() . '/' . self::GATE, '8.6', '8.6.0', '80600'], ['PHP_SECURITY_EVIDENCE_FILE' => $empty]);

        self::assertSame(1, $status);
        self::assertStringContainsString('no recorded official security evidence', $errors);
        self::assertStringContainsString('outcome=FAIL', $errors);
    }

    public function testMissingEvidenceFileFailsClosed(): void
    {
        [$status, , $errors] = self::process(['bash', self::root() . '/' . self::GATE, '8.6', '8.6.0', '80600'], ['PHP_SECURITY_EVIDENCE_FILE' => $this->workspace . '/absent.tsv']);

        self::assertSame(1, $status);
        self::assertStringContainsString('outcome=FAIL', $errors);
    }

    public function testPatchBelowTheRecordedEvidenceFailsClosed(): void
    {
        $record = $this->workspace . '/newer.tsv';
        file_put_contents($record, "8.6\t80601\t8.6.1\tstd-php-runtime-security 1.0.0\thttps://www.php.net/releases/index.php?json&version=8.6\n");

        [$status, , $errors] = self::process(['bash', self::root() . '/' . self::GATE, '8.6', '8.6.0', '80600'], ['PHP_SECURITY_EVIDENCE_FILE' => $record]);

        self::assertSame(1, $status, 'evidence recorded for 8.6.1 does not cover 8.6.0');
        self::assertStringContainsString('below the recorded evidence', $errors);
    }

    public function testMalformedEvidenceRecordFailsClosed(): void
    {
        $record = $this->workspace . '/malformed.tsv';
        file_put_contents($record, "8.6\tnot-a-number\t8.6.0\tstd-php-runtime-security 1.0.0\thttps://www.php.net/releases/\n");

        [$status] = self::process(['bash', self::root() . '/' . self::GATE, '8.6', '8.6.0', '80600'], ['PHP_SECURITY_EVIDENCE_FILE' => $record]);

        self::assertSame(1, $status);
    }

    public function testGateFloorsEqualThePinnedStandardTable(): void
    {
        $standard = (string) file_get_contents(self::root() . '/' . self::STANDARD);
        if (preg_match('/## 2\. Canonical PHP Security Patch Floors(.*?)\n## 3\./s', $standard, $section) !== 1) {
            self::fail('the pinned Standard has no floor section');
        }
        self::assertGreaterThan(0, preg_match_all('/^\| (8\.\d+) \| (8\.\d+\.\d+) \|/m', $section[1], $rows, PREG_SET_ORDER));
        self::assertNotSame([], $rows);

        $gate = (string) file_get_contents(self::root() . '/' . self::GATE);
        foreach ($rows as [, $minor, $patch]) {
            $parts = array_map('intval', explode('.', $patch));
            $id = sprintf('%d%02d%02d', $parts[0], $parts[1], $parts[2]);
            self::assertStringContainsString("$minor) floor=$id ;;", $gate, "the gate carries the pinned floor of PHP $minor");
        }
        self::assertSame(count($rows), preg_match_all('/^\s+8\.\d+\) floor=\d+ ;;/m', $gate), 'the gate carries no floor the pinned Standard does not');
    }

    public function testGatePolicyIdentityMatchesThePinnedManifest(): void
    {
        $manifest = (string) file_get_contents(self::root() . '/docs/php-engineering-standards/STANDARDS_MANIFEST.md');
        $standard = (string) file_get_contents(self::root() . '/' . self::STANDARD);
        $gate = (string) file_get_contents(self::root() . '/' . self::GATE);

        if (preg_match('/\*\*Standard Version:\*\* `([^`]+)`/', $standard, $version) !== 1) {
            self::fail('the pinned Standard declares no version');
        }
        self::assertStringContainsString("policy_version=$version[1]\n", $gate);
        self::assertStringContainsString('policy_snapshot=' . self::pinnedCommit() . "\n", $gate, 'the recorded snapshot is the exact Adoption Commit');
        self::assertStringContainsString("| `std-php-runtime-security` | `$version[1]` |", $manifest, 'the Standard is in the Resolved Applicable Standards Set');
    }

    public function testEvidenceRecordsAreWellFormedAndBoundToTheSnapshot(): void
    {
        $lines = array_filter(
            explode("\n", (string) file_get_contents(self::root() . '/' . self::EVIDENCE)),
            static fn(string $line): bool => $line !== '' && $line[0] !== '#',
        );
        self::assertNotSame([], $lines, 'PHP 8.6 has no numeric floor and needs a record');
        foreach ($lines as $line) {
            $fields = explode("\t", $line);
            self::assertCount(5, $fields, $line);
            self::assertMatchesRegularExpression('/^8\.\d+$/', $fields[0]);
            self::assertMatchesRegularExpression('/^\d{5}$/', $fields[1]);
            self::assertStringStartsWith($fields[0] . '.', $fields[2]);
            self::assertSame('std-php-runtime-security 1.0.0', $fields[3]);
            self::assertStringStartsWith('https://www.php.net/', $fields[4], 'official evidence only');
        }
    }

    public function testNoMinorHasBothAFloorAndEvidence(): void
    {
        $gate = (string) file_get_contents(self::root() . '/' . self::GATE);
        $evidence = (string) file_get_contents(self::root() . '/' . self::EVIDENCE);

        preg_match_all('/^\s+(8\.\d+)\) floor=\d+ ;;/m', $gate, $floors);
        foreach ($floors[1] as $minor) {
            self::assertDoesNotMatchRegularExpression('/^' . preg_quote($minor, '/') . "\t/m", $evidence, "PHP $minor has a canonical floor; package evidence never overrides it");
        }
    }

    private static function pinnedCommit(): string
    {
        $manifest = (string) file_get_contents(self::root() . '/docs/php-engineering-standards/STANDARDS_MANIFEST.md');
        if (preg_match('/\*\*Adoption Commit:\*\* `([0-9a-f]{40})`/', $manifest, $match) !== 1) {
            self::fail('the manifest records no Adoption Commit');
        }

        return $match[1];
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
