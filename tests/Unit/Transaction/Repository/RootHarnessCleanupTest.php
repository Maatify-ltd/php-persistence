<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Executes the installed root harness's own cleanup functions (loaded from the shipped file, not copied) against a
 * scripted observer. Simulated evidence: it proves the query, cursor and DDL attempts of the real cleanup code, not a
 * real server session lifecycle. The script-level lines around it (alias release, exit status, success line) are
 * covered only by source-pattern assertions here and by the native consumer run.
 */
final class RootHarnessCleanupTest extends TestCase
{
    private const HARNESS = __DIR__ . '/../../../../harness/bound-matched-transaction-api.php';

    public static function setUpBeforeClass(): void
    {
        if (function_exists('rootCleanup')) {
            return;
        }
        $source = file_get_contents(self::HARNESS);
        self::assertIsString($source);
        $region = [];
        self::assertSame(1, preg_match('/\/\/ ROOT-CLEANUP-BEGIN\n(.*)\/\/ ROOT-CLEANUP-END/s', $source, $region));
        eval(implode('', array_slice($region, 1, 1))); // The shipped function definitions only.
    }

    /** Calls one of the shipped harness functions by name. */
    private static function harness(string $function, mixed ...$arguments): mixed
    {
        self::assertTrue(is_callable($function));

        return call_user_func_array($function, $arguments);
    }

    public function testACompletedRunWithAnEndedSessionIsDroppedAfterAnAcknowledgedProof(): void
    {
        $observer = new RootFixtureCleanupObserver(['0']);

        self::assertSame('dropped', self::harness('rootCleanup', $observer, 't', '11', true, true));
        self::assertSame(['query', 'close', 'ddl'], $observer->trace);
    }

    public function testAFailedRunOrAnUnownedFixtureSendsNothing(): void
    {
        $failed = new RootFixtureCleanupObserver(['0']);
        $unowned = new RootFixtureCleanupObserver(['0']);

        self::assertNotSame('dropped', self::harness('rootCleanup', $failed, 't', '11', true, false));
        self::assertNotSame('dropped', self::harness('rootCleanup', $unowned, 't', '11', false, true));
        self::assertSame([], $failed->trace);
        self::assertSame([], $unowned->trace);
    }

    /** @param list<string|false|RuntimeException|array{mixed, bool|RuntimeException}> $reads */
    #[DataProvider('unprovenObservations')]
    public function testAnUnendedOrUnprovenSessionSendsNoDdl(array $reads): void
    {
        $observer = new RootFixtureCleanupObserver($reads);

        self::assertSame('the Host session is not proven ended', self::harness('rootCleanup', $observer, 't', '11', true, true));
        self::assertNotContains('ddl', $observer->trace);
    }

    /** @return iterable<string, array{list<string|false|RuntimeException|array{mixed, bool|RuntimeException}>}> */
    public static function unprovenObservations(): iterable
    {
        yield 'live session' => [array_fill(0, 30, '1')];
        yield 'query false' => [[false]];
        yield 'query throws' => [[new RuntimeException('read failed')]];
        yield 'fetch false' => [[[false, true]]];
        yield 'malformed count' => [[['zero', true]]];
        yield 'valid zero but cursor release false' => [[['0', false]]];
        yield 'valid zero but cursor release throws' => [[['0', new RuntimeException('close failed')]]];
    }

    public function testAnInvalidSessionNeverReachesTheServer(): void
    {
        $observer = new RootFixtureCleanupObserver(['0']);

        self::assertNotSame('dropped', self::harness('rootCleanup', $observer, 't', '0', true, true));
        self::assertNotSame('dropped', self::harness('rootCleanup', $observer, 't', '', true, true));
        self::assertSame([], $observer->trace);
    }

    public function testAFailedOrThrowingDropIsNotSuccess(): void
    {
        $falsy = new RootFixtureCleanupObserver(['0']);
        $falsy->ddlResult = false;
        $throwing = new RootFixtureCleanupObserver(['0']);
        $throwing->ddlFault = new RuntimeException('drop failed');

        self::assertSame('the DROP was not acknowledged', self::harness('rootCleanup', $falsy, 't', '11', true, true));
        self::assertSame('the cleanup failed', self::harness('rootCleanup', $throwing, 't', '11', true, true));
    }

    /** @param list<string|false|RuntimeException|array{mixed, bool|RuntimeException}> $reads */
    #[DataProvider('unrecordableSessions')]
    public function testAnUnrecordableSessionIsRefusedWithTheExactReadAttempts(array $reads, int $queries, int $closes): void
    {
        $observer = new RootFixtureCleanupObserver($reads);
        $refusal = null;
        try {
            self::harness('rootSessionId', $observer);
        } catch (RuntimeException $caught) {
            $refusal = $caught;
        }

        // Asserted outside the catch: a framework failure is itself a RuntimeException and must never be swallowed.
        self::assertNotNull($refusal, 'An unrecordable session must be refused');
        self::assertNotInstanceOf(AssertionFailedError::class, $refusal);
        self::assertCount($queries, array_keys($observer->trace, 'query', true));
        self::assertCount($closes, array_keys($observer->trace, 'close', true));
    }

    /** @return iterable<string, array{list<string|false|RuntimeException|array{mixed, bool|RuntimeException}>, int, int}> */
    public static function unrecordableSessions(): iterable
    {
        yield 'zero' => [['0'], 1, 1];
        yield 'leading zero' => [[['07', true]], 1, 1];
        yield 'query false' => [[false], 1, 0];
        yield 'query throws' => [[new RuntimeException('read failed')], 1, 0];
        yield 'fetch false' => [[[false, true]], 1, 1];
        yield 'cursor release false' => [[['7', false]], 1, 1];
    }

    public function testASessionIdentityIsExactPositiveAndAcknowledged(): void
    {
        $observer = new RootFixtureCleanupObserver(['4242']);

        self::assertSame('4242', self::harness('rootSessionId', $observer));
        self::assertSame(['query', 'close'], $observer->trace);
    }

    public function testTheScriptHasASingleCleanupDrop(): void
    {
        $source = (string) file_get_contents(self::HARNESS);

        self::assertStringNotContainsString('DROP TABLE IF EXISTS', $source);
        self::assertSame(1, substr_count($source, 'DROP TABLE'));
    }
}
