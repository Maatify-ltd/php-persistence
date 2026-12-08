<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Maatify\PhpPersistence\Tests\Integration\Transaction\RootFixtureCleanup;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Simulated observer: it proves the cleanup decision, not a real server session lifecycle. */
final class RootFixtureCleanupTest extends TestCase
{
    public function testDropsOnlyAfterEverySessionIsPositivelyEnded(): void
    {
        $observer = $this->observer(['0', '0']);

        self::assertSame(RootFixtureCleanup::DROPPED, RootFixtureCleanup::dropWhenEnded($observer, 't', ['11', '12'], 3, 0));
        self::assertSame(['DROP TABLE `t`'], $observer->executed);
    }

    public function testPollsUntilTheSessionEnds(): void
    {
        $observer = $this->observer(['1', '1', '0']);

        self::assertSame(RootFixtureCleanup::DROPPED, RootFixtureCleanup::dropWhenEnded($observer, 't', ['11'], 5, 0));
        self::assertCount(1, $observer->executed);
    }

    public function testALiveSessionSendsNoDdl(): void
    {
        $observer = $this->observer(['1', '1', '1']);

        self::assertSame(RootFixtureCleanup::LEFT_UNPROVEN, RootFixtureCleanup::dropWhenEnded($observer, 't', ['11'], 3, 0));
        self::assertSame([], $observer->executed);
    }

    public function testAFailedOrMissingObservationSendsNoDdl(): void
    {
        foreach ([[new RuntimeException('read failed')], [false], [null]] as $reads) {
            $observer = $this->observer($reads);

            self::assertNotSame(RootFixtureCleanup::DROPPED, RootFixtureCleanup::dropWhenEnded($observer, 't', ['11'], 3, 0));
            self::assertSame([], $observer->executed);
        }
    }

    public function testASecondSessionStillLiveBlocksTheDrop(): void
    {
        $observer = $this->observer(['0', '1', '1']);

        self::assertSame(RootFixtureCleanup::LEFT_UNPROVEN, RootFixtureCleanup::dropWhenEnded($observer, 't', ['11', '12'], 2, 0));
        self::assertSame([], $observer->executed);
    }

    public function testADropFailureIsReportedAndNeverThrown(): void
    {
        $observer = $this->observer(['0']);
        $observer->dropFails = true;

        self::assertSame(RootFixtureCleanup::LEFT_FAILED, RootFixtureCleanup::dropWhenEnded($observer, 't', ['11'], 3, 0));
    }

    public function testASecondaryCleanupFailureNeverReplacesTheFirstAndTheParentCleanupIsReached(): void
    {
        $first = new RuntimeException('first');
        /** @var \ArrayObject<int, string> $parentReached */
        $parentReached = new \ArrayObject();
        $observer = $this->observer([new RuntimeException('cleanup read failed')]);

        try {
            try {
                throw $first;
            } finally {
                try {
                    RootFixtureCleanup::dropWhenEnded($observer, 't', ['11'], 3, 0);
                } finally {
                    $parentReached[] = 'parent teardown';
                }
            }
        } catch (RuntimeException $caught) {
            self::assertSame($first, $caught);
        }

        self::assertCount(1, $parentReached);
        self::assertSame([], $observer->executed);
    }

    /** @param list<string|false|null|RuntimeException> $reads */
    private function observer(array $reads): RootFixtureCleanupObserver
    {
        return new RootFixtureCleanupObserver($reads);
    }
}
