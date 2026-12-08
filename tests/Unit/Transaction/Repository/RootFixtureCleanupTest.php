<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Maatify\PhpPersistence\Tests\Integration\Transaction\RootFixtureCleanup as Cleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * Cleanup decisions of the root integration fixture on a scripted observer. Everything here is simulated: it proves
 * the query, cursor and DDL attempts the real helper makes, not a real server session lifecycle.
 */
final class RootFixtureCleanupTest extends TestCase
{
    public function testDropsOnlyAfterEverySessionIsPositivelyEndedWithAcknowledgedCursors(): void
    {
        $observer = new RootFixtureCleanupObserver(['0', '0']);

        self::assertSame(Cleanup::DROPPED, Cleanup::dropWhenEnded($observer, 't', ['11', '12'], true, 3, 0));
        self::assertSame(['query', 'close', 'query', 'close', 'ddl'], $observer->trace);
        self::assertStringEndsWith('ID = 12', $observer->queries[1]);
    }

    public function testPollsUntilTheSessionEnds(): void
    {
        $observer = new RootFixtureCleanupObserver(['1', '1', '0']);

        self::assertSame(Cleanup::DROPPED, Cleanup::dropWhenEnded($observer, 't', ['11'], true, 5, 0));
        self::assertSame(['query', 'close', 'query', 'close', 'query', 'close', 'ddl'], $observer->trace);
    }

    public function testAnActuallyEmptySessionSetIsDistinctFromAFailedRegistration(): void
    {
        $empty = new RootFixtureCleanupObserver([]);
        $unregistered = new RootFixtureCleanupObserver([]);

        self::assertSame(Cleanup::DROPPED, Cleanup::dropWhenEnded($empty, 't', [], true, 3, 0));
        self::assertSame(['ddl'], $empty->trace);
        self::assertSame(Cleanup::LEFT_UNPROVEN, Cleanup::dropWhenEnded($unregistered, 't', [], false, 3, 0));
        self::assertSame([], $unregistered->trace);
    }

    public function testALiveSessionSendsNoDdl(): void
    {
        $observer = new RootFixtureCleanupObserver(['1', '1', '1']);

        self::assertSame(Cleanup::LEFT_UNPROVEN, Cleanup::dropWhenEnded($observer, 't', ['11'], true, 3, 0));
        self::assertNotContains('ddl', $observer->trace);
    }

    public function testASecondSessionStillLiveBlocksTheDrop(): void
    {
        $observer = new RootFixtureCleanupObserver(['0', '1', '1']);

        self::assertSame(Cleanup::LEFT_UNPROVEN, Cleanup::dropWhenEnded($observer, 't', ['11', '12'], true, 2, 0));
        self::assertNotContains('ddl', $observer->trace);
    }

    /** @param list<string|false|RuntimeException|array{mixed, bool|RuntimeException}> $reads */
    #[DataProvider('unprovenObservations')]
    public function testAnUnprovenObservationSendsNoDdl(array $reads): void
    {
        $observer = new RootFixtureCleanupObserver($reads);

        self::assertSame(Cleanup::LEFT_UNPROVEN, Cleanup::dropWhenEnded($observer, 't', ['11'], true, 3, 0));
        self::assertNotContains('ddl', $observer->trace);
    }

    /** @return iterable<string, array{list<string|false|RuntimeException|array{mixed, bool|RuntimeException}>}> */
    public static function unprovenObservations(): iterable
    {
        yield 'query false' => [[false, false, false]];
        yield 'query throws' => [[new RuntimeException('read failed')]];
        yield 'fetch false' => [[[false, true]]];
        yield 'fetch null' => [[[null, true]]];
        yield 'malformed count' => [[['zero', true]]];
        yield 'noncanonical zero' => [[['00', true]]];
        yield 'negative count' => [[['-1', true]]];
        yield 'valid zero but cursor release false' => [[['0', false]]];
        yield 'valid zero but cursor release throws' => [[['0', new RuntimeException('close failed')]]];
    }

    #[DataProvider('invalidSessions')]
    public function testAnInvalidRecordedSessionNeverReachesTheServer(string $session): void
    {
        $observer = new RootFixtureCleanupObserver(['0']);

        self::assertSame(Cleanup::LEFT_UNPROVEN, Cleanup::dropWhenEnded($observer, 't', [$session], true, 3, 0));
        self::assertSame([], $observer->trace);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidSessions(): iterable
    {
        yield 'empty' => [''];
        yield 'zero' => ['0'];
        yield 'leading zero' => ['07'];
        yield 'signed' => ['-4'];
        yield 'text' => ['4x'];
    }

    public function testADropThatReportsFailureOrThrowsIsNeverDropped(): void
    {
        $falsy = new RootFixtureCleanupObserver(['0']);
        $falsy->ddlResult = false;
        $throwing = new RootFixtureCleanupObserver(['0']);
        $throwing->ddlFault = new RuntimeException('drop failed');
        $zeroRows = new RootFixtureCleanupObserver(['0']);

        self::assertSame(Cleanup::LEFT_FAILED, Cleanup::dropWhenEnded($falsy, 't', ['11'], true, 3, 0));
        self::assertSame(Cleanup::LEFT_FAILED, Cleanup::dropWhenEnded($throwing, 't', ['11'], true, 3, 0));
        self::assertSame(Cleanup::DROPPED, Cleanup::dropWhenEnded($zeroRows, 't', ['11'], true, 3, 0), 'An affected count of 0 is a valid acknowledgement');
    }

    public function testRegisterReturnsOnlyAnExactAcknowledgedPositiveSession(): void
    {
        $observer = new RootFixtureCleanupObserver(['4242']);

        self::assertSame('4242', Cleanup::register($observer));
        self::assertSame(['query', 'close'], $observer->trace);
    }

    /** @param list<string|false|RuntimeException|array{mixed, bool|RuntimeException}> $reads */
    #[DataProvider('unrecordableSessions')]
    public function testRegisterRefusesAnUnrecordableSession(array $reads): void
    {
        $this->expectException(RuntimeException::class);

        Cleanup::register(new RootFixtureCleanupObserver($reads));
    }

    /** @return iterable<string, array{list<string|false|RuntimeException|array{mixed, bool|RuntimeException}>}> */
    public static function unrecordableSessions(): iterable
    {
        yield 'query false' => [[false]];
        yield 'query throws' => [[new RuntimeException('read failed')]];
        yield 'fetch false' => [[[false, true]]];
        yield 'fetch null' => [[[null, true]]];
        yield 'zero' => [['0']];
        yield 'noncanonical' => [['042']];
        yield 'text' => [['abc']];
        yield 'cursor release false' => [[['42', false]]];
        yield 'cursor release throws' => [[['42', new RuntimeException('close failed')]]];
    }

    public function testACleanupFailureNeverReplacesTheFirstFailureAndTheParentCleanupFollowsIt(): void
    {
        $first = new RuntimeException('first');
        $observer = new RootFixtureCleanupObserver([new RuntimeException('cleanup read failed')]);
        $observer->ddlFault = new RuntimeException('cleanup ddl failed');

        // The helper is what the fixture teardown calls between the test failure and the parent cleanup: it must return.
        try {
            throw $first;
        } catch (RuntimeException $caught) {
            self::assertSame(Cleanup::LEFT_UNPROVEN, Cleanup::dropWhenEnded($observer, 't', ['11'], true, 3, 0));
            self::assertSame($first, $caught);
        }
        self::assertNotContains('ddl', $observer->trace);
    }

    public function testTheActualFixtureTeardownCallsTheHelperInsideATryWhoseFinallyCallsParent(): void
    {
        // Source-pattern witness only: it reads the real tearDown, it does not run the integration fixture.
        $method = new ReflectionMethod(\Maatify\PhpPersistence\Tests\Integration\Transaction\PdoBoundMatchedMutationTransactionIntegrationTest::class, 'tearDown');
        $file = $method->getFileName();
        self::assertIsString($file);
        $lines = array_slice(file($file, FILE_IGNORE_NEW_LINES) ?: [], $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
        $source = implode("\n", $lines);

        self::assertMatchesRegularExpression('/try\s*\{.*RootFixtureCleanup::dropWhenEnded.*\}\s*finally\s*\{\s*parent::tearDown\(\);\s*\}/s', $source);
    }
}
