<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression\Examples;

use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__, 3) . '/examples/safe_matched_identity_usage.php';

/**
 * The failure handling of the matched identity example, without a database: the first Throwable is never replaced,
 * an unexpected or missing receipt gets no cleanup on the PDO, and a fixture cleanup failure without a failure in
 * flight fails the example instead of letting it end green.
 */
final class MatchedIdentityExampleFailureHandlingTest extends TestCase
{
    private static function receipt(
        Effect $effect = Effect::LocalUndone,
        Transaction $transaction = Transaction::HostActive,
        Disposition $disposition = Disposition::HostActiveConfirmed,
        Stage $stage = Stage::Update,
        ?int $code = 1062,
    ): MatchedMutationSettlementDTO {
        return new MatchedMutationSettlementDTO($effect, $transaction, $disposition, $stage, '23000', $code);
    }

    public function testConfirmedLocalUndoLetsTheHostEndItsOwnTransactionOnce(): void
    {
        $ended = 0;
        $secondary = [];

        php_persistence_example_identity_expected_failure(self::receipt(), new RuntimeException('first'), static function () use (&$ended): bool {
            ++$ended;

            return true;
        }, $secondary);

        self::assertSame(1, $ended);
        self::assertSame([], $secondary);
    }

    /** @return iterable<string, array{MatchedMutationSettlementDTO|null}> */
    public static function unconfirmedOutcomes(): iterable
    {
        yield 'no receipt' => [null];
        yield 'a refusal' => [new MatchedMutationSettlementDTO(Effect::NotRun, Transaction::NotObserved, Disposition::NoAccess, Stage::Admission, null, null)];
        yield 'a local undo that still requires a discard' => [self::receipt(disposition: Disposition::DiscardRequired)];
        yield 'a lost Host transaction' => [self::receipt(transaction: Transaction::HostLost, disposition: Disposition::DiscardRequired)];
        yield 'an owned rollback' => [self::receipt(Effect::RolledBack, Transaction::RolledBack, Disposition::IdleConfirmed)];
        yield 'another stage' => [self::receipt(stage: Stage::Read)];
        yield 'another driver code' => [self::receipt(code: 1213)];
    }

    #[DataProvider('unconfirmedOutcomes')]
    public function testAnyOutcomeThatIsNotTheConfirmedOneSendsNoCleanupAndRethrowsTheSameFirstThrowable(?MatchedMutationSettlementDTO $receipt): void
    {
        $ended = 0;
        $secondary = [];
        $first = new RuntimeException('first');

        $thrown = self::thrownBy(static function () use ($receipt, $first, &$ended, &$secondary): void {
            php_persistence_example_identity_expected_failure($receipt, $first, static function () use (&$ended): bool {
                ++$ended;

                return true;
            }, $secondary);
        });

        self::assertSame($first, $thrown);
        self::assertSame(0, $ended, 'No blind cleanup on a PDO whose receipt is not the confirmed one.');
        self::assertSame([], $secondary);
    }

    public function testAFailureThatNeverHappenedIsNotAGreenRun(): void
    {
        $secondary = [];

        $thrown = self::thrownBy(static function () use (&$secondary): void {
            php_persistence_example_identity_expected_failure(self::receipt(), null, static fn(): bool => true, $secondary);
        });

        self::assertInstanceOf(RuntimeException::class, $thrown);
    }

    public function testFailedOrUnacknowledgedHostEndKeepsTheFirstThrowableAndShowsTheSecondary(): void
    {
        foreach ([
            static fn(): bool => throw new RuntimeException('rollback failed'),
            static fn(): bool => false,
        ] as $rollback) {
            $secondary = [];
            $first = new RuntimeException('first');

            $thrown = self::thrownBy(static function () use ($first, $rollback, &$secondary): void {
                php_persistence_example_identity_expected_failure(self::receipt(), $first, $rollback, $secondary);
            });

            self::assertSame($first, $thrown);
            self::assertCount(1, $secondary);
            self::assertNotSame($first, $secondary[0]);
        }
    }

    public function testFixtureCleanupFailureWithoutAFailureInFlightFailsTheExample(): void
    {
        $cleanup = new RuntimeException('DROP failed');

        $thrown = self::thrownBy(static function () use ($cleanup): void {
            php_persistence_example_identity_cleanup(static fn(): never => throw $cleanup, null);
        });

        self::assertSame($cleanup, $thrown, 'A green run must have cleaned up.');
    }

    public function testFixtureCleanupFailureNeverReplacesAFailureInFlight(): void
    {
        $dropped = 0;

        php_persistence_example_identity_cleanup(static function () use (&$dropped): never {
            ++$dropped;

            throw new RuntimeException('DROP failed');
        }, new RuntimeException('first'));

        self::assertSame(1, $dropped, 'Cleanup ran and its failure was reported, not thrown over the first failure.');
    }

    private static function thrownBy(callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $failure) {
            return $failure;
        }
        self::fail('A failure was expected.');
    }
}
