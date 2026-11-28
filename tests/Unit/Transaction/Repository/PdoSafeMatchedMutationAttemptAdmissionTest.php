<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use LogicException;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO as Settlement;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class PdoSafeMatchedMutationAttemptAdmissionTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, list<string>}> */
    public static function invalidPlans(): iterable
    {
        yield 'schema with dot' => ['two.schemas', 'items', 'id', ['status']];
        yield 'whitespace at end' => ['business', "items\n", 'id', ['status']];
        yield 'identifier starts with a digit' => ['business', 'items', '9id', ['status']];
        yield 'name exceeds the supported length' => [str_repeat('a', 65), 'items', 'id', ['status']];
        yield 'quoted column name' => ['business', 'items', 'id', ['`status`']];
        yield 'empty writable columns' => ['business', 'items', 'id', []];
        yield 'duplicate columns are case insensitive' => ['business', 'items', 'id', ['Status', 'status']];
        yield 'target key is not writable' => ['business', 'items', 'id', ['Status', 'ID']];
    }

    /** @param list<string> $columns */
    #[DataProvider('invalidPlans')]
    public function testPlanRejectsInvalidIdentifiersAndWriteShape(string $schema, string $table, string $keyColumn, array $columns): void
    {
        $this->expectException(InvalidTransactionConfigurationException::class);

        new Plan($schema, $table, $keyColumn, $columns);
    }

    /** @return iterable<string, array{int, array<array-key, mixed>}> */
    public static function invalidInputs(): iterable
    {
        yield 'zero key' => [0, ['status' => 'paid']];
        yield 'negative key' => [-2, ['status' => 'paid']];
        yield 'empty set' => [7, []];
        yield 'not in allow list' => [7, ['other' => 1]];
        yield 'incorrectly cased write' => [7, ['STATUS' => 'paid']];
        yield 'target key also in SET' => [7, ['status' => 'paid', 'id' => 8]];
        yield 'float value' => [7, ['status' => 1.5]];
        yield 'array value' => [7, ['status' => ['paid']]];
        yield 'numeric assignment key' => [7, [1 => 'paid']];
    }

    /** @param array<array-key, mixed> $assignments */
    #[DataProvider('invalidInputs')]
    public function testPureRunRejectionProducesItsOwnReceiptBeforeTouchingPdo(
        int $key,
        array $assignments,
    ): void {
        // Genuine PDO object, deliberately without a connection. Reading driver options
        // or sending an SQL statement would throw rather than enter the structural rejection.
        $pdo = (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
        $plan = new Plan('business', 'items', 'id', ['status']);
        $attempt = new Attempt();

        try {
            $attempt->run($pdo, $plan, $key, $assignments, Ownership::Owned);
            self::fail('Invalid mutation input must be rejected.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertNoAccess($attempt);
            self::assertFalse(TransactionConnectionClaim::exists($pdo));
        }
    }

    public function testInstalledClaimIsNeverReleasedByAnotherAttempt(): void
    {
        $pdo = (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
        $plan = new Plan('business', 'items', 'id', ['status']);
        $attempt = new Attempt();

        TransactionConnectionClaim::acquire($pdo);
        try {
            try {
                $attempt->run($pdo, $plan, 7, ['status' => 'paid'], Ownership::JoinHost);
                self::fail('An already claimed PDO must be rejected before I/O.');
            } catch (InvalidTransactionConfigurationException) {
                $first = $attempt->settlement();
                self::assertNoAccess($attempt);
                self::assertTrue(TransactionConnectionClaim::exists($pdo));
            }

            try {
                $attempt->run($pdo, $plan, 7, ['status' => 'paid'], Ownership::Owned);
                self::fail('A completed attempt cannot be reused by switching its ownership mode.');
            } catch (LogicException) {
                self::assertSame($first, $attempt->settlement());
                self::assertTrue(TransactionConnectionClaim::exists($pdo));
            }

            $other = new Attempt();
            try {
                $other->run($pdo, $plan, 7, ['status' => 'paid'], Ownership::Owned);
                self::fail('A different attempt does not acquire this PDO.');
            } catch (InvalidTransactionConfigurationException) {
                self::assertNoAccess($other);
                self::assertNotSame($first, $other->settlement());
                self::assertTrue(TransactionConnectionClaim::exists($pdo));
            }
        } finally {
            TransactionConnectionClaim::release($pdo);
        }
    }

    private static function assertNoAccess(Attempt $attempt): void
    {
        $receipt = $attempt->settlement();
        self::assertInstanceOf(Settlement::class, $receipt);
        self::assertSame(Effect::NotRun, $receipt->operationOutcome);
        self::assertSame(Transaction::NotObserved, $receipt->transactionOutcome);
        self::assertSame(Disposition::NoAccess, $receipt->disposition);
        self::assertSame(Stage::Admission, $receipt->failureStage);
        self::assertNull($receipt->sqlState);
        self::assertNull($receipt->driverCode);
    }
}
