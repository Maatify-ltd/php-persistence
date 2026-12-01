<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression\Examples;

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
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
    private static function attemptWithReceipt(): PdoSafeMatchedMutationAttempt
    {
        $attempt = new PdoSafeMatchedMutationAttempt();
        $plan = new SafeMatchedIdentityMutationPlan('s', 't', ['id' => MatchedMutationIdentityDomain::integer(1, 9)], ['v']);
        $pdo = (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
        try {
            $attempt->runByIdentity($pdo, $plan, 100, ['v' => 1]);
        } catch (InvalidTransactionConfigurationException) {
            // A refusal leaves a NoAccess receipt and touches no connection.
        }
        self::assertInstanceOf(MatchedMutationSettlementDTO::class, $attempt->settlement());

        return $attempt;
    }

    public function testExpectedSettledFailureLetsTheHostEndItsOwnTransactionOnce(): void
    {
        $ended = 0;
        $secondary = [];

        php_persistence_example_identity_expected_failure(
            self::attemptWithReceipt(),
            new RuntimeException('first'),
            static fn(?MatchedMutationSettlementDTO $receipt): bool => $receipt !== null,
            static function () use (&$ended): bool {
                ++$ended;

                return true;
            },
            $secondary,
        );

        self::assertSame(1, $ended);
        self::assertSame([], $secondary);
    }

    public function testUnexpectedOrMissingReceiptSendsNoCleanupAndRethrowsTheSameFirstThrowable(): void
    {
        foreach ([self::attemptWithReceipt(), new PdoSafeMatchedMutationAttempt()] as $attempt) {
            $ended = 0;
            $secondary = [];
            $first = new RuntimeException('first');

            $thrown = self::thrownBy(static function () use ($attempt, $first, &$ended, &$secondary): void {
                php_persistence_example_identity_expected_failure(
                    $attempt,
                    $first,
                    static fn(?MatchedMutationSettlementDTO $receipt): bool => false,
                    static function () use (&$ended): bool {
                        ++$ended;

                        return true;
                    },
                    $secondary,
                );
            });

            self::assertSame($first, $thrown);
            self::assertSame(0, $ended, 'No blind cleanup on a PDO whose receipt is not the expected one.');
            self::assertSame([], $secondary);
        }
    }

    public function testAFailureThatNeverHappenedIsNotAGreenRun(): void
    {
        $secondary = [];

        $thrown = self::thrownBy(static function () use (&$secondary): void {
            php_persistence_example_identity_expected_failure(
                self::attemptWithReceipt(),
                null,
                static fn(?MatchedMutationSettlementDTO $receipt): bool => true,
                static fn(): bool => true,
                $secondary,
            );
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
                php_persistence_example_identity_expected_failure(
                    self::attemptWithReceipt(),
                    $first,
                    static fn(?MatchedMutationSettlementDTO $receipt): bool => true,
                    $rollback,
                    $secondary,
                );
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
