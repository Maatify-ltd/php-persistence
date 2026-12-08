<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Executes the shipped harness's real cleanup functions and its real trailing finally / exit / success block, in a
 * subprocess, with a scripted observer and no database. Only the code between the two shipped markers and from the
 * script's `} finally {` to its end is taken from the file; nothing is copied. Simulated evidence.
 */
final class RootHarnessScriptExitTest extends TestCase
{
    private const HARNESS = __DIR__ . '/../../../../harness/bound-matched-transaction-api.php';

    /**
     * @param string $setup PHP run after the scripted observer exists: reads, DDL behaviour, completion
     * @return array{int, string, string, string} exit status, stdout, stderr, observer trace
     */
    private function script(string $setup, bool $primary): array
    {
        $source = (string) file_get_contents(self::HARNESS);
        $region = [];
        self::assertSame(1, preg_match('/\/\/ ROOT-CLEANUP-BEGIN\n(.*)\/\/ ROOT-CLEANUP-END/s', $source, $region));
        $tail = substr($source, (int) strrpos($source, '} finally {'));
        $script = "<?php\ndeclare(strict_types=1);\nrequire " . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ";\n"
            . implode('', array_slice($region, 1, 1))
            . "\$pdo = new stdClass(); \$table = 'consumer_root_probe'; \$session = '11'; \$created = true; \$completed = false;\n"
            . "\$observer = new Maatify\\PhpPersistence\\Tests\\Unit\\Transaction\\Repository\\RootFixtureCleanupObserver([]);\n"
            . $setup . "\n"
            . "register_shutdown_function(static function () use (\$observer): void { fwrite(STDOUT, 'TRACE=' . implode(',', \$observer->trace) . \"\\n\"); });\n"
            . "try {\n" . ($primary ? "    throw new DomainException('the first failure');\n" : '') . $tail;
        $file = tempnam(sys_get_temp_dir(), 'rootexit');
        self::assertIsString($file);
        file_put_contents($file, $script);
        $process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $status = proc_close($process);
        unlink($file);
        preg_match('/^TRACE=(.*)$/m', $out, $trace);

        return [$status, $out, $err, $trace[1] ?? '?'];
    }

    public function testAVerifiedCompletedRunDropsPrintsSuccessAndExitsZero(): void
    {
        [$status, $out, , $trace] = $this->script('$completed = true; $observer->setReads([\'0\']);', false);

        self::assertSame(0, $status);
        self::assertStringContainsString('Consumer bound root API verified.', $out);
        self::assertSame('query,close,ddl', $trace);
    }

    /** @return iterable<string, array{string}> */
    public static function unacknowledgedCleanups(): iterable
    {
        yield 'session not proven ended' => ['$completed = true; $observer->setReads(array_fill(0, 30, \'1\'));'];
        yield 'observation fails' => ['$completed = true; $observer->setReads([false]);'];
        yield 'valid zero but cursor release fails' => ['$completed = true; $observer->setReads([[\'0\', false]]);'];
        yield 'DROP not acknowledged' => ['$completed = true; $observer->setReads([\'0\']); $observer->ddlResult = false;'];
        yield 'DROP throws' => ['$completed = true; $observer->setReads([\'0\']); $observer->ddlFault = new RuntimeException(\'drop failed\');'];
    }

    #[DataProvider('unacknowledgedCleanups')]
    public function testAnUnacknowledgedCleanupWithoutAPrimaryFailureExitsNonzeroWithoutSuccess(string $setup): void
    {
        [$status, $out, $err] = $this->script($setup, false);

        self::assertSame(1, $status);
        self::assertStringNotContainsString('Consumer bound root API verified.', $out);
        self::assertStringContainsString('left in place', $err);
    }

    public function testAnUnendedSessionSendsNoDdl(): void
    {
        [, , , $trace] = $this->script('$completed = true; $observer->setReads(array_fill(0, 30, \'1\'));', false);

        self::assertStringNotContainsString('ddl', $trace);
    }

    public function testAFailedRunSendsNoDdlAndTheFirstFailureEscapesWithoutSuccess(): void
    {
        [$status, $out, $err, $trace] = $this->script('$completed = false; $observer->setReads([\'0\']); $observer->ddlFault = new RuntimeException(\'cleanup ddl failed\');', true);

        self::assertSame(255, $status, 'The uncaught first failure ends the script');
        self::assertStringContainsString('DomainException: the first failure', $out . $err);
        self::assertStringNotContainsString('cleanup ddl failed', $out . $err);
        self::assertStringNotContainsString('Consumer bound root API verified.', $out);
        self::assertSame('', $trace);
    }

    public function testACleanupFailureAfterACompletedBodyDoesNotHideAFirstFailure(): void
    {
        [$status, $out, $err] = $this->script('$completed = true; $observer->setReads([false]);', true);

        self::assertSame(255, $status);
        self::assertStringContainsString('DomainException: the first failure', $out . $err);
        self::assertStringNotContainsString('Consumer bound root API verified.', $out);
    }
}
