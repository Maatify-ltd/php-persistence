<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression\Examples;

use Closure;
use LogicException;
use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\Enum\PageReadHostActionEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadPolicyEnum;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\Exception\InvalidPaginationQueryException;
use Maatify\PhpPersistence\Pagination\Repository\PdoOneShotPageReadAttempt;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;
use Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\RootFixtureCleanupObserver;
use PDO;
use PHPUnit\Framework\AssertionFailedError;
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
        $host = ['pdo' => $pdo, 'session' => '42', 'state' => 'usable'];
        $ended = [];
        $secondary = [];
        $primary = new RuntimeException('primary');

        $thrown = null;
        try {
            php_persistence_example_fail_after_host_action($primary, PageReadHostActionEnum::ResolveHostScope, $host, static fn(PDO $pdo): bool => $pdo->rollBack(), static function (string $session) use (&$ended): void {
                $ended[] = $session;
            }, $secondary);
        } catch (Throwable $escaped) {
            $thrown = $escaped;
        }

        self::assertSame($primary, $thrown, 'The original failure escapes, not the recovery failure.');
        self::assertSame(['host rollback failed'], array_map(static fn(Throwable $failure): string => $failure->getMessage(), $secondary));
        self::assertSame(['rollBack'], $pdo->calls, 'Only the Host resolution itself ran on the PDO.');
        self::assertSame(['42'], $ended);
        self::assertSame(['pdo' => null, 'session' => '42', 'state' => 'retired'], $host);
        self::assertInstanceOf(LogicException::class, $this->thrownBy(static fn() => php_persistence_example_host_pdo($host)));
    }

    public function testUnacknowledgedHostResolutionIsNotTreatedAsResolved(): void
    {
        $pdo = $this->recordingPdo(rollBack: static fn(): bool => false);
        $host = ['pdo' => $pdo, 'session' => '7', 'state' => 'usable'];

        $secondary = php_persistence_example_apply_host_action(PageReadHostActionEnum::ResolveHostScope, $host, static fn(PDO $pdo): bool => $pdo->rollBack(), static function (string $session): void {});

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
        $host = ['pdo' => $pdo, 'session' => '9', 'state' => 'usable'];
        $secondary = [];
        $primary = new RuntimeException('primary');
        $endSession = static fn(string $session): never => throw new RuntimeException('retire failed');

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
        self::assertSame(['pdo' => null, 'session' => '9', 'state' => 'unresolved'], $host, 'A null reference is not proof that the session ended.');
        self::assertFalse($result);
        self::assertSame(0, $dropped, 'The fixture is left to lifecycle cleanup while the session is unresolved.');
        self::assertSame(['retire failed'], array_map(static fn(Throwable $failure): string => $failure->getMessage(), $secondary));
    }

    public function testNoneNeedsNoExtraActionAndNormalCleanupDropsTheFixture(): void
    {
        $pdo = $this->recordingPdo();
        $host = ['pdo' => $pdo, 'session' => '3', 'state' => 'usable'];
        $secondary = [];

        self::assertSame([], php_persistence_example_apply_host_action(PageReadHostActionEnum::None, $host, static fn(PDO $pdo): never => throw new LogicException('not called'), static fn(string $session): never => throw new LogicException('not called')));
        self::assertSame('usable', $host['state']);
        $dropped = 0;
        self::assertTrue(php_persistence_example_cleanup($host, static fn(string $session): never => throw new LogicException('not called'), static function () use (&$dropped): void {
            ++$dropped;
        }, null, $secondary));
        self::assertSame(1, $dropped);
        self::assertSame(['inTransaction'], $pdo->calls, 'An idle usable session is only checked locally.');

        $retired = ['pdo' => null, 'session' => null, 'state' => 'retired'];
        self::assertTrue(php_persistence_example_cleanup($retired, static fn(string $session): never => throw new LogicException('not called'), static function (): void {}, null, $secondary));
    }

    public function testCleanupWithAPrimaryFailureRetiresFirstAndOnlyRecordsItsOwnFailures(): void
    {
        $pdo = $this->recordingPdo();
        $host = ['pdo' => $pdo, 'session' => '5', 'state' => 'usable'];
        $secondary = [];
        $ended = [];

        $result = php_persistence_example_cleanup($host, static function (string $session) use (&$ended): void {
            $ended[] = $session;
        }, static fn(): never => throw new RuntimeException('drop failed'), new RuntimeException('primary'), $secondary);

        self::assertFalse($result);
        self::assertSame(['5'], $ended, 'A usable session is stopped before cleanup while a failure is in flight.');
        self::assertSame([], $pdo->calls);
        self::assertSame(['drop failed'], array_map(static fn(Throwable $failure): string => $failure->getMessage(), $secondary));
    }

    public function testCleanupFailuresPropagateWithoutAPrimaryFailure(): void
    {
        $unresolved = ['pdo' => $this->recordingPdo(inTransaction: true), 'session' => '6', 'state' => 'usable'];
        $secondary = [];
        try {
            php_persistence_example_cleanup($unresolved, static fn(string $session): never => throw new RuntimeException('retire failed'), static fn(): never => throw new LogicException('not called'), null, $secondary);
            self::fail('A retirement failure without a primary failure propagates.');
        } catch (RuntimeException $retireFailure) {
            self::assertSame('retire failed', $retireFailure->getMessage());
        }

        $idle = ['pdo' => $this->recordingPdo(), 'session' => '8', 'state' => 'usable'];
        try {
            php_persistence_example_cleanup($idle, static fn(string $session): never => throw new LogicException('not called'), static fn(): never => throw new RuntimeException('drop failed'), null, $secondary);
            self::fail('A drop failure without a primary failure propagates.');
        } catch (RuntimeException $dropFailure) {
            self::assertSame('drop failed', $dropFailure->getMessage());
        }
    }

    /**
     * Negative control on the real confirmation helper: KILL is acknowledged
     * but the session stays listed until the deadline. Retirement is not
     * recorded, the primary is kept, and the fixture is not dropped.
     */
    public function testAcknowledgedKillWithoutObservedAbsenceLeavesTheSessionUnresolved(): void
    {
        $kills = [];
        $observations = 0;
        $clock = 0.0;
        $endSession = static function (string $session) use (&$kills, &$observations, &$clock): void {
            php_persistence_example_end_session(
                $session,
                static function (string $id) use (&$kills): int {
                    $kills[] = $id;

                    return 0;
                },
                static function (string $id) use (&$observations): bool {
                    ++$observations;

                    return true;
                },
                1.0,
                static function () use (&$clock): float {
                    return $clock;
                },
                static function () use (&$clock): void {
                    $clock += 0.25;
                },
            );
        };
        $pdo = $this->recordingPdo();
        $host = ['pdo' => $pdo, 'session' => '11', 'state' => 'usable'];
        $secondary = [];
        $primary = new RuntimeException('primary');

        $thrown = null;
        try {
            php_persistence_example_fail_after_host_action($primary, PageReadHostActionEnum::StopAndReconcileConnection, $host, static fn(PDO $pdo): bool => true, $endSession, $secondary);
        } catch (Throwable $escaped) {
            $thrown = $escaped;
        }
        $dropped = 0;
        $result = php_persistence_example_cleanup($host, $endSession, static function () use (&$dropped): void {
            ++$dropped;
        }, $primary, $secondary);

        self::assertSame($primary, $thrown);
        self::assertSame(['11'], $kills, 'KILL is sent once and never retried.');
        self::assertSame(5, $observations, 'The observation is bounded by the deadline.');
        self::assertSame(['The stopped Host session was still present at the deadline.'], array_map(static fn(Throwable $failure): string => $failure->getMessage(), $secondary));
        self::assertSame('unresolved', $host['state'], 'An acknowledged KILL is not proof that the session ended.');
        self::assertFalse($result);
        self::assertSame(0, $dropped);
        self::assertSame([], $pdo->calls, 'Nothing is sent on the stopped PDO.');
    }

    public function testObservedDisappearanceConfirmsTheEndAndAllowsTheDrop(): void
    {
        $listed = [true, true, false];
        $pauses = 0;
        $endSession = static function (string $session) use (&$listed, &$pauses): void {
            php_persistence_example_end_session($session, static fn(string $id): int => 0, static function (string $id) use (&$listed): bool {
                return (bool) array_shift($listed);
            }, 5.0, static fn(): float => 0.0, static function () use (&$pauses): void {
                ++$pauses;
            });
        };
        $host = ['pdo' => $this->recordingPdo(), 'session' => '12', 'state' => 'usable'];

        self::assertSame([], php_persistence_example_retire($host, $endSession));
        self::assertSame('retired', $host['state']);
        self::assertSame(2, $pauses, 'Retirement waited until the session was no longer listed.');
        $dropped = 0;
        $secondary = [];
        self::assertTrue(php_persistence_example_cleanup($host, $endSession, static function () use (&$dropped): void {
            ++$dropped;
        }, new RuntimeException('primary'), $secondary));
        self::assertSame(1, $dropped);
    }

    /** A positive id that PHP int cannot represent. */
    private const LARGE_SESSION = '9223372036854775808';

    /** EX-02: the session identity stays the exact decimal string through retirement and the fixture KILL and observation. */
    public function testALargeSessionIdentityIsPreservedExactlyThroughRetirementKillAndObservation(): void
    {
        self::assertFalse(filter_var(self::LARGE_SESSION, FILTER_VALIDATE_INT), 'The fixture id is beyond the PHP integer range.');
        $killed = [];
        $observed = [];
        $endSession = static function (string $session) use (&$killed, &$observed): void {
            php_persistence_example_end_session($session, static function (string $id) use (&$killed): int {
                $killed[] = $id;

                return 0;
            }, static function (string $id) use (&$observed): bool {
                $observed[] = $id;

                return false;
            }, 1.0);
        };
        $host = ['pdo' => $this->recordingPdo(), 'session' => self::LARGE_SESSION, 'state' => 'usable'];

        self::assertSame([], php_persistence_example_retire($host, $endSession));

        self::assertSame([self::LARGE_SESSION], $killed);
        self::assertSame([self::LARGE_SESSION], $observed);
        self::assertSame(['pdo' => null, 'session' => self::LARGE_SESSION, 'state' => 'retired'], $host);
    }

    /** EX-02: the observation helper queries the exact id and answers only a canonical count. */
    public function testTheSessionObservationQueriesTheExactIdAndAnswersOnlyACanonicalCount(): void
    {
        $listed = new RootFixtureCleanupObserver(['1']);
        self::assertTrue(php_persistence_example_session_listed($listed, self::LARGE_SESSION), 'A canonical positive count is a present session.');
        self::assertSame(['SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ' . self::LARGE_SESSION], $listed->queries);
        self::assertSame(['query', 'close'], $listed->trace, 'The cursor is released.');

        self::assertFalse(php_persistence_example_session_listed(new RootFixtureCleanupObserver(['0']), self::LARGE_SESSION), 'A canonical zero is the only proof of absence.');
        self::assertFalse(php_persistence_example_session_listed(new RootFixtureCleanupObserver([[0, true]]), '11'), 'A fetched integer zero is the same proof.');
        self::assertTrue(php_persistence_example_session_listed(new RootFixtureCleanupObserver(['2']), '11'));
    }

    /** @return iterable<string, array{string|false|RuntimeException|array{mixed, bool|RuntimeException}, string}> */
    public static function untrustedObservations(): iterable
    {
        yield 'the query failed' => [false, 'The session observation failed'];
        yield 'the fetched value is false' => [[false, true], 'The session observation was not canonical'];
        yield 'the fetched value is empty' => ['', 'The session observation was not canonical'];
        yield 'a non-canonical count' => ['00', 'The session observation was not canonical'];
        yield 'a non-numeric count' => ['none', 'The session observation was not canonical'];
        yield 'a signed count' => ['-1', 'The session observation was not canonical'];
        yield 'the cursor release returned false' => [['0', false], 'The session observation cursor release was not acknowledged'];
        yield 'the query threw' => [new RuntimeException('read failed'), 'read failed'];
        yield 'the cursor release threw' => [['0', new RuntimeException('close failed')], 'close failed'];
    }

    /**
     * EX-02: an unreadable observation throws the helper's own refusal, never "absent". The negative control asserts outside the
     * catch region, so a PHPUnit assertion failure can never be mistaken for the refusal it looks for.
     *
     * @param string|false|RuntimeException|array{mixed, bool|RuntimeException} $read
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('untrustedObservations')]
    public function testAnUnreadableObservationIsRefusedAndNeverReadAsAbsent(string|false|RuntimeException|array $read, string $message): void
    {
        $failure = $this->thrownBy(static fn() => php_persistence_example_session_listed(new RootFixtureCleanupObserver([$read]), '11'));

        self::assertInstanceOf(RuntimeException::class, $failure);
        self::assertNotInstanceOf(AssertionFailedError::class, $failure, 'The refusal is the helper\'s, not a PHPUnit assertion.');
        self::assertSame($message, $failure->getMessage());
    }

    /** EX-02: the session end proof treats an unreadable observation as "not proven", never as "ended". */
    public function testTheSessionEndedProofNeverAnswersEndedFromAnUnreadableObservation(): void
    {
        self::assertFalse(php_persistence_example_session_ended(new RootFixtureCleanupObserver([false]), '11'));
        self::assertFalse(php_persistence_example_session_ended(new RootFixtureCleanupObserver([[false, true]]), '11'));
        self::assertFalse(php_persistence_example_session_ended(new RootFixtureCleanupObserver([['0', false]]), '11'));
        self::assertTrue(php_persistence_example_session_ended(new RootFixtureCleanupObserver(['0']), '11'));
    }

    /**
     * EX-02: the actual Host acquisition path (not a literal state) keeps a decimal id beyond the PHP integer range exactly,
     * acknowledges the cursor release, and that acquired state feeds the existing retirement KILL and observation witnesses.
     */
    public function testTheActualHostAcquisitionPreservesALargeSessionIdentityAndFeedsRetirement(): void
    {
        $acquiring = new RootFixtureCleanupObserver([[self::LARGE_SESSION, true]]);

        $host = php_persistence_example_host($acquiring);

        self::assertSame(self::LARGE_SESSION, $host['session'], 'No cast narrows the acquired identity.');
        self::assertSame(['SELECT CONNECTION_ID()'], $acquiring->queries);
        self::assertSame(['query', 'close'], $acquiring->trace, 'The cursor release is acknowledged.');
        $killed = [];
        $observed = [];
        $secondary = php_persistence_example_retire($host, static function (string $session) use (&$killed, &$observed): void {
            php_persistence_example_end_session($session, static function (string $id) use (&$killed): int {
                $killed[] = $id;

                return 0;
            }, static function (string $id) use (&$observed): bool {
                $observed[] = $id;

                return false;
            }, 1.0);
        });

        self::assertSame([], $secondary);
        self::assertSame([self::LARGE_SESSION], $killed);
        self::assertSame([self::LARGE_SESSION], $observed);
        self::assertSame('retired', $host['state']);
        self::assertSame('42', php_persistence_example_host(new RootFixtureCleanupObserver([[42, true]]))['session'], 'A driver-native integer id becomes its decimal string.');
    }

    /** @return iterable<string, array{string|false|RuntimeException|array{mixed, bool|RuntimeException}}> */
    public static function untrustedAcquisitions(): iterable
    {
        yield 'the query failed' => [false];
        yield 'the fetched value is false' => [[false, true]];
        yield 'zero' => [['0', true]];
        yield 'a leading zero' => [['007', true]];
        yield 'not a number' => [['x', true]];
        yield 'a float' => [[9.2e18, true]];
        yield 'the cursor release returned false' => [['42', false]];
    }

    /**
     * EX-02: a Host session identity that cannot be read exactly is refused at acquisition, never recorded.
     *
     * @param string|false|RuntimeException|array{mixed, bool|RuntimeException} $read
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('untrustedAcquisitions')]
    public function testAnUntrustedSessionAcquisitionIsRefused(string|false|RuntimeException|array $read): void
    {
        $failure = $this->thrownBy(static fn() => php_persistence_example_host(new RootFixtureCleanupObserver([$read])));

        self::assertInstanceOf(RuntimeException::class, $failure);
        self::assertNotInstanceOf(AssertionFailedError::class, $failure);
    }

    /** EX-02: a non-canonical id is refused before any KILL or observation. */
    public function testANonCanonicalSessionIdentityIsRefusedBeforeKillAndObservation(): void
    {
        foreach (['0', '007', '-5', '1.5', '1e3', 'x', '', ' 9', "9\n"] as $invalid) {
            $touched = 0;
            $failure = $this->thrownBy(static function () use ($invalid, &$touched): void {
                php_persistence_example_end_session($invalid, static function (string $id) use (&$touched): int {
                    ++$touched;

                    return 0;
                }, static function (string $id) use (&$touched): bool {
                    ++$touched;

                    return false;
                }, 1.0);
            });

            self::assertSame('Invalid session identity', $failure->getMessage());
            self::assertSame(0, $touched);
        }
    }

    /** EX-02: a Host that never recorded a session identity cannot be proven retired. */
    public function testAHostWithoutASessionIdentityIsNeverRetiredWithoutProof(): void
    {
        $host = ['pdo' => $this->recordingPdo(), 'session' => null, 'state' => 'usable'];
        $ended = 0;

        $secondary = php_persistence_example_retire($host, static function (string $session) use (&$ended): void {
            ++$ended;
        });

        self::assertSame(0, $ended);
        self::assertSame('unresolved', $host['state']);
        self::assertCount(1, $secondary);
    }

    /** EX-01: a stopped Host connection is refused before any attempt exists, so no receipt is read and no recovery runs. */
    public function testAStoppedHostIsRefusedBeforeAnyAttemptAndWithoutRecovery(): void
    {
        foreach (['retired', 'unresolved'] as $state) {
            /** @var array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'} $host */
            $host = ['pdo' => null, 'session' => $state === 'retired' ? null : '77', 'state' => $state];
            $before = $host;
            $recovered = [];
            $attempt = ['attempt' => null];
            $secondary = [];

            $failure = $this->thrownBy(function () use (&$attempt, &$host, &$secondary, &$recovered): void {
                php_persistence_example_read_page(
                    PageReadPolicyEnum::SnapshotRequired,
                    $attempt,
                    $host,
                    $this->query(),
                    $this->config(),
                    static fn(array $row): array => $row,
                    static function (PDO $pdo) use (&$recovered): bool {
                        $recovered[] = 'resolve';

                        return true;
                    },
                    static function (string $session) use (&$recovered): void {
                        $recovered[] = 'end:' . $session;
                    },
                    $secondary,
                );
            });

            self::assertInstanceOf(LogicException::class, $failure);
            self::assertNull($attempt['attempt'], 'No attempt exists for a call that never ran.');
            self::assertSame([], $recovered, 'No Host action is applied to an invocation that never ran.');
            self::assertSame([], $secondary);
            self::assertSame($before, $host, 'A refused call changes nothing.');
        }
    }

    /**
     * F147-01: the by-reference output is cleared before any pre-run refusal, so a variable that still holds an earlier
     * invocation's attempt never reaches the Host as this invocation's. The earlier receipt is untouched and no recovery or I/O runs.
     */
    public function testAStoppedHostClearsAPreviousAttemptOutputAndTouchesNothing(): void
    {
        /** @var array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'} $usable */
        $usable = ['pdo' => $this->recordingPdo(), 'session' => '31', 'state' => 'usable'];
        $secondary = [];
        $previous = ['attempt' => null];
        $this->thrownBy(function () use (&$previous, &$usable, &$secondary): void {
            php_persistence_example_read_page(PageReadPolicyEnum::SnapshotRequired, $previous, $usable, $this->query(), $this->config(), static fn(array $row): array => $row, static fn(PDO $pdo): bool => true, static function (string $session): void {}, $secondary);
        });
        $previousAttempt = $previous['attempt'];
        self::assertInstanceOf(PdoOneShotPageReadAttempt::class, $previousAttempt);
        $previousReceipt = $previousAttempt->settlement();
        self::assertNotNull($previousReceipt, 'The earlier invocation has its own receipt.');

        foreach (['retired', 'unresolved'] as $state) {
            $otherPdo = $this->recordingPdo();
            /** @var array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'} $stopped */
            $stopped = ['pdo' => $otherPdo, 'session' => '88', 'state' => $state];
            $before = $stopped;
            $recovered = [];
            $output = $previous;
            $stoppedSecondary = [];

            $failure = $this->thrownBy(function () use (&$output, &$stopped, &$stoppedSecondary, &$recovered): void {
                php_persistence_example_read_page(
                    PageReadPolicyEnum::SnapshotRequired,
                    $output,
                    $stopped,
                    $this->query(),
                    $this->config(),
                    static fn(array $row): array => $row,
                    static function (PDO $pdo) use (&$recovered): bool {
                        $recovered[] = 'resolve';

                        return true;
                    },
                    static function (string $session) use (&$recovered): void {
                        $recovered[] = 'end:' . $session;
                    },
                    $stoppedSecondary,
                );
            });

            self::assertInstanceOf(LogicException::class, $failure);
            self::assertNull($output['attempt'], 'A previous invocation\'s attempt never survives a pre-invocation refusal.');
            self::assertSame($previousReceipt, $previousAttempt->settlement(), 'The earlier receipt is unchanged.');
            self::assertSame([], $recovered, 'No Host action runs for a call that never ran.');
            self::assertSame([], $otherPdo->calls, 'No I/O reaches any PDO.');
            self::assertSame([], $stoppedSecondary);
            self::assertSame($before, $stopped);
        }
    }

    /**
     * EX-01: each invocation owns a new attempt, and the Host reads the receipt of exactly that invocation. A refusal by the
     * attempt's own admission keeps its own receipt and never reuses an earlier one.
     */
    public function testEachInvocationOwnsANewAttemptAndTheHostReadsThatReceipt(): void
    {
        /** @var array{pdo: ?PDO, session: ?string, state: 'usable'|'unresolved'|'retired'} $host */
        $host = ['pdo' => $this->recordingPdo(), 'session' => '31', 'state' => 'usable'];
        $secondary = [];
        $attempts = [];

        foreach ([PageReadPolicyEnum::SnapshotRequired, PageReadPolicyEnum::SnapshotOrHostTransaction] as $policy) {
            $attempt = ['attempt' => null];
            $failure = $this->thrownBy(function () use ($policy, &$attempt, &$host, &$secondary): void {
                php_persistence_example_read_page($policy, $attempt, $host, $this->query(), $this->config(), static fn(array $row): array => $row, static fn(PDO $pdo): bool => true, static function (string $session): void {}, $secondary);
            });

            self::assertInstanceOf(InvalidPaginationQueryException::class, $failure, 'The attempt\'s own admission refused the unqualified PDO.');
            $owned = $attempt['attempt'];
            self::assertInstanceOf(PdoOneShotPageReadAttempt::class, $owned);
            self::assertSame(PageReadHostActionEnum::None, $owned->settlement()?->hostAction, 'The receipt of this very invocation.');
            self::assertNotContains($owned, $attempts, 'Every invocation owns a new attempt.');
            $attempts[] = $owned;
        }

        self::assertSame('usable', $host['state'], 'An admission refusal with action NONE needs no recovery.');
        self::assertSame([], $secondary);
    }

    private function query(): PdoPaginationQueryDescriptor
    {
        return new PdoPaginationQueryDescriptor('SELECT COUNT(*) FROM t', [], 'SELECT COUNT(*) FROM t', [], 'SELECT id FROM t', []);
    }

    private function config(): PaginationConfig
    {
        return new PaginationConfig(new SortWhitelist(['id' => 'id']), 'id', SortDirectionEnum::Asc, 'id', SortDirectionEnum::Asc);
    }

    /** @return iterable<string, array{Closure(string): (int|false), string|null}> */
    public static function killResults(): iterable
    {
        yield 'KILL returns false' => [static fn(string $id): false => false, 'The fixture KILL was not acknowledged.'];
        yield 'KILL fails with another error' => [self::killFailingWith(1095, 'denied'), 'denied'];
        yield 'thread already absent (1094), absence still observed' => [self::killFailingWith(1094, 'unknown thread'), null];
    }

    /** @param Closure(string): (int|false) $kill */
    #[\PHPUnit\Framework\Attributes\DataProvider('killResults')]
    public function testKillResultIsCheckedBeforeObservation(Closure $kill, ?string $failure): void
    {
        $observations = 0;
        $host = ['pdo' => $this->recordingPdo(), 'session' => '13', 'state' => 'usable'];

        $secondary = php_persistence_example_retire($host, static function (string $session) use ($kill, &$observations): void {
            php_persistence_example_end_session($session, $kill, static function (string $id) use (&$observations): bool {
                ++$observations;

                return false;
            }, 1.0);
        });

        if ($failure === null) {
            self::assertSame([], $secondary);
            self::assertSame('retired', $host['state']);
            self::assertSame(1, $observations, 'An absent thread is still confirmed by observation.');

            return;
        }
        self::assertSame([$failure], array_map(static fn(Throwable $error): string => $error->getMessage(), $secondary));
        self::assertSame('unresolved', $host['state']);
        self::assertSame(0, $observations, 'No observation can confirm an end that was not requested.');
    }

    /** @return Closure(string): never */
    private static function killFailingWith(int $code, string $message): Closure
    {
        return static function (string $id) use ($code, $message): never {
            $failure = new \PDOException($message);
            $failure->errorInfo = ['HY000', $code, $message];

            throw $failure;
        };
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
