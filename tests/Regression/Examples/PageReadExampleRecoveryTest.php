<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression\Examples;

use Closure;
use LogicException;
use Maatify\PhpPersistence\Pagination\Enum\PageReadHostActionEnum;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__, 3) . '/examples/pagination_page_read_usage.php';

/**
 * Failure paths of the page read example's recovery helpers, without a
 * database. The recording PDO stands for the suspect Host connection: after a
 * failed or unacknowledged recovery it receives no further call.
 */
final class PageReadExampleRecoveryTest extends TestCase
{
    public function testFailedHostResolutionStopsTheConnectionAndKeepsThePrimary(): void
    {
        $pdo = $this->recordingPdo(rollBack: static fn(): never => throw new RuntimeException('host rollback failed'));
        $host = ['pdo' => $pdo, 'session' => 42, 'state' => 'usable'];
        $ended = [];
        $secondary = [];
        $primary = new RuntimeException('primary');

        $thrown = null;
        try {
            php_persistence_example_fail_after_host_action($primary, PageReadHostActionEnum::ResolveHostScope, $host, static fn(PDO $pdo): bool => $pdo->rollBack(), static function (int $session) use (&$ended): void {
                $ended[] = $session;
            }, $secondary);
        } catch (Throwable $escaped) {
            $thrown = $escaped;
        }

        self::assertSame($primary, $thrown, 'The original failure escapes, not the recovery failure.');
        self::assertSame(['host rollback failed'], array_map(static fn(Throwable $failure): string => $failure->getMessage(), $secondary));
        self::assertSame(['rollBack'], $pdo->calls, 'Only the Host resolution itself ran on the PDO.');
        self::assertSame([42], $ended);
        self::assertSame(['pdo' => null, 'session' => 42, 'state' => 'retired'], $host);
        self::assertInstanceOf(LogicException::class, $this->thrownBy(static fn() => php_persistence_example_host_pdo($host)));
    }

    public function testUnacknowledgedHostResolutionIsNotTreatedAsResolved(): void
    {
        $pdo = $this->recordingPdo(rollBack: static fn(): bool => false);
        $host = ['pdo' => $pdo, 'session' => 7, 'state' => 'usable'];

        $secondary = php_persistence_example_apply_host_action(PageReadHostActionEnum::ResolveHostScope, $host, static fn(PDO $pdo): bool => $pdo->rollBack(), static function (int $session): void {});

        self::assertSame(['The Host scope resolution was not acknowledged.'], array_map(static fn(Throwable $failure): string => $failure->getMessage(), $secondary));
        self::assertSame('retired', $host['state']);
        self::assertSame(['rollBack'], $pdo->calls);
    }

    /** @return iterable<string, array{PageReadHostActionEnum|null}> */
    public static function stoppingActions(): iterable
    {
        yield 'STOP_AND_RECONCILE_CONNECTION' => [PageReadHostActionEnum::StopAndReconcileConnection];
        yield 'no receipt' => [null];
    }

    /** A failed retirement leaves the session unresolved: no SQL on the PDO, no fixture drop, same primary. */
    #[\PHPUnit\Framework\Attributes\DataProvider('stoppingActions')]
    public function testFailedRetirementKeepsThePrimaryAndSkipsTheFixtureDrop(?PageReadHostActionEnum $action): void
    {
        $pdo = $this->recordingPdo();
        $host = ['pdo' => $pdo, 'session' => 9, 'state' => 'usable'];
        $secondary = [];
        $primary = new RuntimeException('primary');
        $endSession = static fn(int $session): never => throw new RuntimeException('retire failed');

        $thrown = null;
        try {
            php_persistence_example_fail_after_host_action($primary, $action, $host, static fn(PDO $pdo): bool => true, $endSession, $secondary);
        } catch (Throwable $escaped) {
            $thrown = $escaped;
        }
        $dropped = 0;
        $result = php_persistence_example_cleanup($host, $endSession, static function () use (&$dropped): void {
            ++$dropped;
        }, $primary, $secondary);

        self::assertSame($primary, $thrown);
        self::assertSame([], $pdo->calls, 'No SQL or state call on the suspect PDO.');
        self::assertSame(['pdo' => null, 'session' => 9, 'state' => 'unresolved'], $host, 'A null reference is not proof that the session ended.');
        self::assertFalse($result);
        self::assertSame(0, $dropped, 'The fixture is left to lifecycle cleanup while the session is unresolved.');
        self::assertSame(['retire failed'], array_map(static fn(Throwable $failure): string => $failure->getMessage(), $secondary));
    }

    public function testNoneNeedsNoExtraActionAndNormalCleanupDropsTheFixture(): void
    {
        $pdo = $this->recordingPdo();
        $host = ['pdo' => $pdo, 'session' => 3, 'state' => 'usable'];
        $secondary = [];

        self::assertSame([], php_persistence_example_apply_host_action(PageReadHostActionEnum::None, $host, static fn(PDO $pdo): never => throw new LogicException('not called'), static fn(int $session): never => throw new LogicException('not called')));
        self::assertSame('usable', $host['state']);
        $dropped = 0;
        self::assertTrue(php_persistence_example_cleanup($host, static fn(int $session): never => throw new LogicException('not called'), static function () use (&$dropped): void {
            ++$dropped;
        }, null, $secondary));
        self::assertSame(1, $dropped);
        self::assertSame(['inTransaction'], $pdo->calls, 'An idle usable session is only checked locally.');

        $retired = ['pdo' => null, 'session' => 0, 'state' => 'retired'];
        self::assertTrue(php_persistence_example_cleanup($retired, static fn(int $session): never => throw new LogicException('not called'), static function (): void {}, null, $secondary));
    }

    public function testCleanupWithAPrimaryFailureRetiresFirstAndOnlyRecordsItsOwnFailures(): void
    {
        $pdo = $this->recordingPdo();
        $host = ['pdo' => $pdo, 'session' => 5, 'state' => 'usable'];
        $secondary = [];
        $ended = [];

        $result = php_persistence_example_cleanup($host, static function (int $session) use (&$ended): void {
            $ended[] = $session;
        }, static fn(): never => throw new RuntimeException('drop failed'), new RuntimeException('primary'), $secondary);

        self::assertFalse($result);
        self::assertSame([5], $ended, 'A usable session is stopped before cleanup while a failure is in flight.');
        self::assertSame([], $pdo->calls);
        self::assertSame(['drop failed'], array_map(static fn(Throwable $failure): string => $failure->getMessage(), $secondary));
    }

    public function testCleanupFailuresPropagateWithoutAPrimaryFailure(): void
    {
        $unresolved = ['pdo' => $this->recordingPdo(inTransaction: true), 'session' => 6, 'state' => 'usable'];
        $secondary = [];
        try {
            php_persistence_example_cleanup($unresolved, static fn(int $session): never => throw new RuntimeException('retire failed'), static fn(): never => throw new LogicException('not called'), null, $secondary);
            self::fail('A retirement failure without a primary failure propagates.');
        } catch (RuntimeException $retireFailure) {
            self::assertSame('retire failed', $retireFailure->getMessage());
        }

        $idle = ['pdo' => $this->recordingPdo(), 'session' => 8, 'state' => 'usable'];
        try {
            php_persistence_example_cleanup($idle, static fn(int $session): never => throw new LogicException('not called'), static fn(): never => throw new RuntimeException('drop failed'), null, $secondary);
            self::fail('A drop failure without a primary failure propagates.');
        } catch (RuntimeException $dropFailure) {
            self::assertSame('drop failed', $dropFailure->getMessage());
        }
    }

    /**
     * @param (Closure(): bool)|null $rollBack
     * @return PDO&object{calls: list<string>}
     */
    private function recordingPdo(?Closure $rollBack = null, bool $inTransaction = false): PDO
    {
        return new class ($rollBack, $inTransaction) extends PDO {
            /** @var list<string> */
            public array $calls = [];

            /** @param (Closure(): bool)|null $onRollBack */
            public function __construct(private readonly ?Closure $onRollBack, private readonly bool $active) {}

            public function rollBack(): bool
            {
                $this->calls[] = 'rollBack';

                return $this->onRollBack === null ? true : ($this->onRollBack)();
            }

            public function inTransaction(): bool
            {
                $this->calls[] = 'inTransaction';

                return $this->active;
            }

            public function exec(string $statement): int
            {
                $this->calls[] = 'exec';

                return 0;
            }

            public function beginTransaction(): bool
            {
                $this->calls[] = 'beginTransaction';

                return true;
            }

            public function commit(): bool
            {
                $this->calls[] = 'commit';

                return true;
            }
        };
    }

    private function thrownBy(callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $failure) {
            return $failure;
        }

        self::fail('Expected a Throwable.');
    }
}
