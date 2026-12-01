<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use LogicException;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as IdentityPlan;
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
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use stdClass;

/** Admission, lifecycle and claim rules of runByIdentity() that never need a real connection. */
final class PdoSafeMatchedMutationAttemptIdentityTest extends TestCase
{
    private static function plan(): IdentityPlan
    {
        return new IdentityPlan('business', 'rules', ['tenant_id' => Domain::integer(1, 100), 'code' => Domain::text()], ['effect']);
    }

    private static function untouchedPdo(): PDO
    {
        // Genuine PDO object without a connection: any driver access would throw instead of reaching the structural rejection.
        return (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
    }

    /** @return iterable<string, array{mixed, array<array-key, mixed>}> */
    public static function invalidInputs(): iterable
    {
        yield 'scalar for a composite plan' => ['ABC', ['effect' => 'deny']];
        yield 'missing identity column' => [['tenant_id' => 1], ['effect' => 'deny']];
        yield 'extra identity column' => [['tenant_id' => 1, 'code' => 'a', 'x' => 1], ['effect' => 'deny']];
        yield 'integer outside its range' => [['tenant_id' => 101, 'code' => 'a'], ['effect' => 'deny']];
        yield 'integer given as float' => [['tenant_id' => 1.0, 'code' => 'a'], ['effect' => 'deny']];
        yield 'text given as int' => [['tenant_id' => 1, 'code' => 5], ['effect' => 'deny']];
        yield 'null identity' => [null, ['effect' => 'deny']];
        yield 'object identity' => [new stdClass(), ['effect' => 'deny']];
        yield 'empty assignments' => [['tenant_id' => 1, 'code' => 'a'], []];
        yield 'assignment outside the allow list' => [['tenant_id' => 1, 'code' => 'a'], ['other' => 1]];
        yield 'identity column in SET' => [['tenant_id' => 1, 'code' => 'a'], ['effect' => 'deny', 'code' => 'b']];
        yield 'float assignment' => [['tenant_id' => 1, 'code' => 'a'], ['effect' => 1.5]];
    }

    /** @param array<array-key, mixed> $assignments */
    #[DataProvider('invalidInputs')]
    public function testInvalidInputIsRefusedBeforeTheClaimAndBeforeAnyIo(mixed $identity, array $assignments): void
    {
        $pdo = self::untouchedPdo();
        $attempt = new Attempt();

        try {
            // The identity is mixed at runtime so that a weak caller is refused, not coerced: reach it as such.
            (new ReflectionMethod(Attempt::class, 'runByIdentity'))->invoke($attempt, $pdo, self::plan(), $identity, $assignments);
            self::fail('Invalid input must be refused.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertNoAccess($attempt);
            self::assertFalse(TransactionConnectionClaim::exists($pdo));
        }
    }

    public function testEitherEntryPointConsumesTheOneShotInstanceAndKeepsItsFirstReceipt(): void
    {
        $pdo = self::untouchedPdo();
        $attempt = new Attempt();
        try {
            $attempt->runByIdentity($pdo, self::plan(), 'ABC', ['effect' => 'deny']);
            self::fail('A scalar for a composite plan must be refused.');
        } catch (InvalidTransactionConfigurationException) {
        }
        $first = $attempt->settlement();
        self::assertNoAccess($attempt);

        $followUps = [
            static fn() => $attempt->run($pdo, new Plan('business', 'items', 'id', ['status']), 7, ['status' => 'paid'], Ownership::Owned),
            static fn() => $attempt->runByIdentity($pdo, self::plan(), ['tenant_id' => 1, 'code' => 'a'], ['effect' => 'deny']),
        ];
        foreach ($followUps as $followUp) {
            try {
                $followUp();
                self::fail('A used attempt cannot start again, through either entry point.');
            } catch (LogicException) {
                self::assertSame($first, $attempt->settlement());
            }
        }

        $legacy = new Attempt();
        try {
            $legacy->run($pdo, new Plan('business', 'items', 'id', ['status']), 0, ['status' => 'paid'], Ownership::Owned);
            self::fail('A non positive key must be refused.');
        } catch (InvalidTransactionConfigurationException) {
        }
        $legacyFirst = $legacy->settlement();
        try {
            $legacy->runByIdentity($pdo, self::plan(), ['tenant_id' => 1, 'code' => 'a'], ['effect' => 'deny']);
            self::fail('A used attempt cannot start the other entry point.');
        } catch (LogicException) {
            self::assertSame($legacyFirst, $legacy->settlement());
        }
    }

    public function testInstalledClaimIsNeverReleasedByAnIdentityAttempt(): void
    {
        $pdo = self::untouchedPdo();
        $attempt = new Attempt();

        TransactionConnectionClaim::acquire($pdo);
        try {
            try {
                $attempt->runByIdentity($pdo, self::plan(), ['tenant_id' => 1, 'code' => 'a'], ['effect' => 'deny']);
                self::fail('An already claimed PDO must be refused before I/O.');
            } catch (InvalidTransactionConfigurationException) {
                self::assertNoAccess($attempt);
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
