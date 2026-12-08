<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use LogicException;
use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Tests\Integration\Transaction\PdoBoundMatchedMutationTransactionIntegrationTest as Fixture;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

/**
 * Runs the real tearDown of the root integration fixture (no database) against a scripted observer. Simulated evidence
 * for the cleanup decision and the parent teardown; the real server session lifecycle is covered by the native run.
 */
final class RootFixtureTeardownTest extends TestCase
{
    /** @param list<string> $sessions */
    private function fixture(RootFixtureCleanupObserver $observer, RootFixtureConnectionProbe $probe, array $sessions = ['11'], bool $registered = true, bool $created = true): Fixture
    {
        $fixture = new Fixture('testFixtureSeam');
        foreach (['observer' => $observer, 'table' => 'it_root_probe', 'sessions' => $sessions, 'registered' => $registered, 'created' => $created] as $name => $value) {
            (new ReflectionProperty(Fixture::class, $name))->setValue($fixture, $value);
        }
        (new ReflectionProperty(IntegrationTestCase::class, 'connections'))->setValue($fixture, [$probe]);

        return $fixture;
    }

    /** Runs the fixture's actual protected tearDown. */
    private function tearDownOf(Fixture $fixture): void
    {
        (new ReflectionClass($fixture))->getMethod('tearDown')->invoke($fixture);
    }

    public function testAProvenEndedFixtureIsDroppedAndTheParentTeardownRuns(): void
    {
        $observer = new RootFixtureCleanupObserver(['0']);
        $probe = new RootFixtureConnectionProbe();

        $this->tearDownOf($this->fixture($observer, $probe));

        self::assertSame(['query', 'close', 'ddl'], $observer->trace);
        self::assertSame(1, $probe->checks, 'The parent tearDown ran');
    }

    public function testAFailedReadSendsNoDdlAndTheParentTeardownStillRuns(): void
    {
        $observer = new RootFixtureCleanupObserver([new RuntimeException('read failed')]);
        $probe = new RootFixtureConnectionProbe();

        $this->tearDownOf($this->fixture($observer, $probe));

        self::assertSame(['query'], $observer->trace);
        self::assertSame(1, $probe->checks);
    }

    public function testAFailedDropIsNotThrownAndTheParentTeardownStillRuns(): void
    {
        $observer = new RootFixtureCleanupObserver(['0']);
        $observer->ddlFault = new RuntimeException('drop failed');
        $probe = new RootFixtureConnectionProbe();

        $this->tearDownOf($this->fixture($observer, $probe));

        self::assertSame(['query', 'close', 'ddl'], $observer->trace);
        self::assertSame(1, $probe->checks);
    }

    public function testAnUnregisteredOrUnownedFixtureSendsNothingAndTheParentTeardownStillRuns(): void
    {
        foreach ([[false, true], [true, false]] as [$registered, $created]) {
            $observer = new RootFixtureCleanupObserver(['0']);
            $probe = new RootFixtureConnectionProbe();

            $this->tearDownOf($this->fixture($observer, $probe, ['11'], $registered, $created));

            self::assertSame([], $observer->trace);
            self::assertSame(1, $probe->checks);
        }
    }

    public function testTheFirstFailureEscapesUnchangedThroughTheActualTeardown(): void
    {
        $first = new LogicException('first');
        $observer = new RootFixtureCleanupObserver([new RuntimeException('cleanup read failed')]);
        $observer->ddlFault = new RuntimeException('cleanup ddl failed');
        $probe = new RootFixtureConnectionProbe();
        $fixture = $this->fixture($observer, $probe);

        $escaped = null;
        try {
            try {
                throw $first;
            } finally {
                $this->tearDownOf($fixture); // The real cleanup runs while the first failure is in flight.
            }
        } catch (LogicException $caught) {
            $escaped = $caught;
        }

        self::assertSame($first, $escaped);
        self::assertNotContains('ddl', $observer->trace);
        self::assertSame(1, $probe->checks);
    }
}
