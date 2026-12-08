<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression\Examples;

use Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\RootFixtureCleanupObserver;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 3) . '/examples/_bootstrap.php';

/**
 * SIMULATED evidence, not a native run: executes the real session-end proof of examples/_bootstrap.php and the real
 * teardown tail of examples/composite_resource_scope_usage.php (extracted from the file, run in a subprocess) with a
 * scripted observer. The expected failure path deliberately stops the owner, so the fixture may be dropped only after a
 * completed run and an independent positive proof that exactly the Host session ended; otherwise it is left and a
 * completed run fails, and a failure already in flight is never replaced. The native run is the example smoke.
 */
final class CompositeResourceScopeExampleTeardownTest extends TestCase
{
    private const EXAMPLE = __DIR__ . '/../../../examples/composite_resource_scope_usage.php';

    public function testTheSessionEndProofNeedsACanonicalZeroWithAnAcknowledgedCursorRelease(): void
    {
        $ended = new RootFixtureCleanupObserver(['1', '0']);
        self::assertTrue(php_persistence_example_session_ended($ended, '11'));
        self::assertSame(['query', 'close', 'query', 'close'], $ended->trace);

        foreach ([[false], [new RuntimeException('gone')], [['0', false]], ['00'], ['none']] as $reads) {
            $observer = new RootFixtureCleanupObserver($reads);
            self::assertFalse(php_persistence_example_session_ended($observer, '11'), 'Not proven, and it never throws.');
        }
        $invalid = new RootFixtureCleanupObserver(['0']);
        self::assertFalse(php_persistence_example_session_ended($invalid, '0'));
        self::assertSame([], $invalid->trace, 'A non-canonical session id is never queried.');
    }

    public function testTheSessionIdentityIsReadStrictly(): void
    {
        self::assertSame('42', php_persistence_example_session_id(new RootFixtureCleanupObserver(['42'])));
        foreach (['0', '007', 'x', ['42', false], false] as $read) {
            try {
                php_persistence_example_session_id(new RootFixtureCleanupObserver([$read]));
                self::fail('A non-canonical or unacknowledged session identity is refused.');
            } catch (RuntimeException) {
            }
        }
    }

    /**
     * Runs the example's real teardown tail in a subprocess.
     *
     * @return array{int, string, string, string} exit status, stdout, stderr, observer trace
     */
    private function tail(string $setup, bool $primary): array
    {
        $source = (string) file_get_contents(self::EXAMPLE);
        $tail = substr($source, (int) strrpos($source, '} finally {'));
        $script = "<?php\ndeclare(strict_types=1);\nrequire " . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ";\n"
            . 'require_once ' . var_export((string) realpath(dirname(__DIR__, 3) . '/examples/_bootstrap.php'), true) . ";\n"
            . "\$table = 'php_persistence_example_resource_scope_probe'; \$created = true; \$failure = null; \$session = '11';\n"
            . "\$observer = new Maatify\\PhpPersistence\\Tests\\Unit\\Transaction\\Repository\\RootFixtureCleanupObserver([]);\n"
            . $setup . "\n"
            . "register_shutdown_function(static function () use (\$observer): void { fwrite(STDOUT, 'TRACE=' . implode(',', \$observer->trace) . \"\\n\"); });\n"
            . "try {\n" . ($primary ? "    \$failure = new DomainException('the first failure');\n    throw \$failure;\n" : '') . $tail;
        $file = tempnam(sys_get_temp_dir(), 'scopeexample');
        self::assertIsString($file);
        file_put_contents($file, $script);
        $process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $status = proc_close($process);
        unlink($file);
        $trace = [];
        preg_match('/^TRACE=(.*)$/m', $out, $trace);

        return [$status, $out, $err, $trace[1] ?? '?'];
    }

    public function testACompletedRunWithAProvenSessionEndDropsTheFixture(): void
    {
        [$status, , , $trace] = $this->tail('$observer->setReads([\'0\']);', false);

        self::assertSame(0, $status);
        self::assertSame('query,close,ddl', $trace);
    }

    public function testACompletedRunWithoutAProvenSessionEndLeavesTheFixtureAndFails(): void
    {
        [$status, $out, $err, $trace] = $this->tail('$observer->setReads(array_fill(0, 30, \'1\'));', false);

        self::assertSame(255, $status, 'A green run must have cleaned up.');
        self::assertStringContainsString('left for the disposable environment', $err);
        self::assertStringContainsString('The Host session end was not proven', $out . $err);
        self::assertStringNotContainsString('ddl', $trace);
    }

    public function testAnUnacknowledgedDropFailsACompletedRun(): void
    {
        [$status, $out, $err, $trace] = $this->tail('$observer->setReads([\'0\']); $observer->ddlResult = false;', false);

        self::assertSame(255, $status);
        self::assertStringContainsString('The fixture cleanup was not acknowledged.', $out . $err);
        self::assertSame('query,close,ddl', $trace);
    }

    public function testAFailureInFlightSendsNoDdlAndIsNeverReplaced(): void
    {
        [$status, $out, $err, $trace] = $this->tail('$observer->setReads([\'0\']); $observer->ddlFault = new RuntimeException(\'cleanup ddl failed\');', true);

        self::assertSame(255, $status);
        self::assertStringContainsString('DomainException: the first failure', $out . $err);
        self::assertStringNotContainsString('cleanup ddl failed', $out . $err);
        self::assertStringNotContainsString('The Host session end was not proven', $out . $err);
        self::assertSame('', $trace, 'No session read and no DDL after a failure.');
    }

    public function testAMissingSessionIdentityIsNeverTreatedAsEnded(): void
    {
        [$status, , $err, $trace] = $this->tail('$session = null; $observer->setReads([\'0\']);', false);

        self::assertSame(255, $status);
        self::assertStringContainsString('left for the disposable environment', $err);
        self::assertSame('', $trace);
    }

    public function testTheExpectedFailureIsRecognizedOnlyByItsExactTrackedFirstAndEvidence(): void
    {
        $source = (string) file_get_contents(self::EXAMPLE);
        self::assertStringNotContainsString('catch (PDOException', $source, 'The expected path is never inferred from a class.');
        self::assertStringContainsString('if ($track->first === null || $escaped !== $track->first) {', $source);
        self::assertStringContainsString('$owner->failureOf($rejected, $track->first)', $source);
        self::assertStringContainsString('$track->releases === 1', $source, 'The actual release callback count is checked.');
        self::assertStringContainsString('$session = php_persistence_example_session_id($pdo);', $source, 'The Host session is registered before any work on it.');
    }
}
