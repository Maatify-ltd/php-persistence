<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression\Examples;

use Closure;
use LogicException;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__, 3) . '/examples/transaction_attempt_usage.php';

/**
 * Failure paths of the transaction attempt example's recovery helpers,
 * without a database: the original failure always escapes, a failed or
 * unacknowledged recovery stops the PDO, and retirement needs a confirmed end.
 */
final class TransactionAttemptExampleRecoveryTest extends TestCase
{
    /** @return iterable<string, array{TransactionAttemptHostActionEnum|null, Closure(PDO): bool, Closure(int): void, string, list<string>}> */
    public static function recoveries(): iterable
    {
        $ended = static function (int $session): void {};
        $notEnded = static fn(int $session): never => throw new RuntimeException('retire failed');
        $acknowledged = static fn(PDO $pdo): bool => true;
        $failedResolution = static fn(PDO $pdo): never => throw new RuntimeException('host rollback failed');

        yield 'NONE needs no action' => [TransactionAttemptHostActionEnum::None, $acknowledged, $notEnded, 'usable', []];
        yield 'acknowledged Host resolution' => [TransactionAttemptHostActionEnum::ResolveHostScope, $acknowledged, $notEnded, 'usable', []];
        yield 'unacknowledged Host resolution stops the PDO' => [TransactionAttemptHostActionEnum::ResolveHostScope, static fn(PDO $pdo): bool => false, $ended, 'retired', ['The Host scope resolution was not acknowledged.']];
        yield 'failed Host resolution and failed retirement' => [TransactionAttemptHostActionEnum::ResolveHostScope, $failedResolution, $notEnded, 'unresolved', ['host rollback failed', 'retire failed']];
        yield 'STOP with a confirmed end' => [TransactionAttemptHostActionEnum::StopAndReconcileConnection, $acknowledged, $ended, 'retired', []];
        yield 'no receipt and a failed retirement' => [null, $acknowledged, $notEnded, 'unresolved', ['retire failed']];
    }

    /**
     * @param Closure(PDO): bool $resolve
     * @param Closure(int): void $endSession
     * @param list<string> $secondaryMessages
     */
    #[DataProvider('recoveries')]
    public function testRecoveryKeepsTheOriginalFailure(?TransactionAttemptHostActionEnum $action, Closure $resolve, Closure $endSession, string $state, array $secondaryMessages): void
    {
        $pdo = new class extends PDO {
            public function __construct() {}
        };
        $host = ['pdo' => $pdo, 'session' => 21, 'state' => 'usable'];
        $secondary = [];
        $primary = new RuntimeException('primary');

        $thrown = null;
        try {
            php_persistence_example_tx_fail($primary, $action, $host, $resolve, $endSession, $secondary);
        } catch (Throwable $escaped) {
            $thrown = $escaped;
        }

        self::assertSame($primary, $thrown);
        self::assertSame($state, $host['state']);
        self::assertSame($state === 'usable', $host['pdo'] !== null, 'A stopped PDO is dropped at once.');
        self::assertSame($secondaryMessages, array_map(static fn(Throwable $failure): string => $failure->getMessage(), $secondary));
        if ($state !== 'usable') {
            self::assertInstanceOf(LogicException::class, $this->thrownBy(static fn() => php_persistence_example_tx_pdo($host)));
        }
    }

    public function testAcknowledgedKillIsNotProofUntilTheSessionDisappears(): void
    {
        $kills = 0;
        $failure = $this->thrownBy(static function () use (&$kills): void {
            php_persistence_example_tx_end_session(5, static function (int $id) use (&$kills): int {
                ++$kills;

                return 0;
            }, static fn(int $id): bool => true, 0.2);
        });
        self::assertSame('The stopped Host session was still present at the deadline.', $failure->getMessage());
        self::assertSame(1, $kills, 'KILL is never retried.');

        $listed = [true, false];
        php_persistence_example_tx_end_session(5, static fn(int $id): int => 0, static function (int $id) use (&$listed): bool {
            return (bool) array_shift($listed);
        }, 5.0);
        self::assertSame([], $listed, 'The end is confirmed only once the session is no longer listed.');

        self::assertSame('The fixture KILL was not acknowledged.', $this->thrownBy(static fn() => php_persistence_example_tx_end_session(5, static fn(int $id): false => false, static fn(int $id): never => throw new LogicException('not observed'), 1.0))->getMessage());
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
