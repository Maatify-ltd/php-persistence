<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Error;
use LogicException;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\ProtectedTransactionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationOwnerRegistration;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationTerminalRecord;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt as Bound;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim as Claim;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use Throwable;
use WeakReference;

/**
 * Authority registry and lifecycle of the bound matched identity attempt (#132 S1-U1).
 *
 * Every connection here is a constructor-less native PDO: any driver access, including an attribute read,
 * raises an Error. A package refusal that is raised before that Error therefore proves, structurally, that
 * the refusal was made in memory with no driver interaction.
 */
final class PdoBoundMatchedMutationAuthorityTest extends TestCase
{
    private static function pdo(): PDO
    {
        return (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
    }

    private static function plan(): Plan
    {
        return new Plan('s', 't', ['id' => Domain::integer(0, 999)], ['v']);
    }

    /** Mixed at runtime, like the entry point's own contract: an invalid identity is refused at admission. */
    private static function invalidIdentity(): mixed
    {
        return null;
    }

    /** @return array<string, int> */
    private static function values(): array
    {
        return ['v' => 1];
    }

    private static function registrationOf(Owner $owner): MatchedMutationOwnerRegistration
    {
        $registration = (new ReflectionProperty(Owner::class, 'registration'))->getValue($owner);
        self::assertInstanceOf(MatchedMutationOwnerRegistration::class, $registration);

        return $registration;
    }

    /** @return int Live records in the single registry. */
    private static function trackedConnections(): int
    {
        $claims = (new ReflectionProperty(Claim::class, 'claims'))->getValue();

        return $claims instanceof \WeakMap ? count($claims) : 0;
    }

    /** @return list<object> */
    private static function objects(object ...$objects): array
    {
        return array_values($objects);
    }

    private static function refusal(callable $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $failure) {
            return $failure;
        }
        self::fail('A refusal was expected.');
    }

    private static function assertNoAccessReceipt(Bound $attempt): void
    {
        $receipt = $attempt->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Effect::NotRun, $receipt->operationOutcome);
        self::assertSame(Transaction::NotObserved, $receipt->transactionOutcome);
        self::assertSame(Disposition::NoAccess, $receipt->disposition);
        self::assertSame(Stage::Admission, $receipt->failureStage);
        self::assertNull($receipt->sqlState);
        self::assertNull($receipt->driverCode);
    }

    /** @param class-string<Throwable> $type */
    private static function assertPackageRefusal(Throwable $failure, string $type): void
    {
        self::assertInstanceOf($type, $failure);
        self::assertInstanceOf(PhpPersistenceExceptionInterface::class, $failure);
        self::assertInstanceOf(SystemMaatifyException::class, $failure);
        // The Maatify family extends RuntimeException, never the native LogicException of the legacy refusals.
        self::assertFalse(self::isNativeLogic($failure));
    }

    private static function isNativeLogic(Throwable $failure): bool
    {
        return $failure instanceof LogicException;
    }

    public function testRegistrationIsMemoryOnlyAndClaimsNothing(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);

        self::assertFalse(Claim::exists($pdo), 'Registration alone is not a claim.');
        self::assertFalse($owner->isStopped());
        Claim::acquire($pdo);
        self::assertTrue(Claim::exists($pdo), 'An idle registered owner keeps the established legacy eligibility.');
        Claim::release($pdo);
        self::assertFalse(Claim::exists($pdo));
    }

    public function testAttemptsAreFreshFinalAndUnstarted(): void
    {
        $owner = Owner::guardedNonStrictIdentity(self::pdo());
        $first = $owner->newAttempt();
        $second = $owner->newAttempt();

        self::assertNotSame($first, $second);
        self::assertNull($first->settlement());
        self::assertNull($second->settlement());
        self::assertTrue((new ReflectionClass(Owner::class))->isFinal());
        self::assertTrue((new ReflectionClass(Bound::class))->isFinal());
    }

    public function testDuplicateLiveRegistrationAndClaimedConnectionAreRefusedWithoutDriverCalls(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        foreach ([fn() => Owner::strictIdentity($pdo), fn() => Owner::guardedNonStrictIdentity($pdo)] as $duplicate) {
            self::assertPackageRefusal(self::refusal($duplicate), InvalidTransactionConfigurationException::class);
        }
        self::assertFalse($owner->isStopped(), 'A refused duplicate leaves the first owner untouched.');

        $claimed = self::pdo();
        Claim::acquire($claimed);
        self::assertPackageRefusal(self::refusal(fn() => Owner::strictIdentity($claimed)), InvalidTransactionConfigurationException::class);
        self::assertTrue(Claim::exists($claimed), 'The legacy claim is untouched.');
        Claim::release($claimed);
        self::assertFalse(Claim::exists($claimed));
    }

    public function testAbandonedIdleRegistrationExpiresWithItsOwner(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $registration = WeakReference::create(self::registrationOf($owner));
        unset($owner);
        self::assertNotNull($registration->get(), 'A live attempt keeps its owner identity registered.');
        unset($attempt);
        gc_collect_cycles();
        self::assertNull($registration->get());

        self::assertInstanceOf(Owner::class, Owner::strictIdentity($pdo), 'An idle registration with no live owner or attempt may be replaced.');
    }

    public function testForeignPdoIsRefusedInMemoryAndNothingIsClaimed(): void
    {
        $pdo = self::pdo();
        $foreign = self::pdo();
        $attempt = Owner::strictIdentity($pdo)->newAttempt();

        $failure = self::refusal(fn() => $attempt->runByIdentity($foreign, self::plan(), 1, self::values()));

        self::assertPackageRefusal($failure, InvalidTransactionConfigurationException::class);
        self::assertNoAccessReceipt($attempt);
        self::assertFalse(Claim::exists($pdo));
        self::assertFalse(Claim::exists($foreign));
    }

    public function testExplicitJoinHostIsRefusedBeforeAuthorityAndNothingIsClaimed(): void
    {
        $pdo = self::pdo();
        $attempt = Owner::strictIdentity($pdo)->newAttempt();

        $failure = self::refusal(fn() => $attempt->runByIdentity($pdo, self::plan(), 1, self::values(), Ownership::JoinHost));

        self::assertPackageRefusal($failure, InvalidTransactionConfigurationException::class);
        self::assertNoAccessReceipt($attempt);
        self::assertFalse(Claim::exists($pdo));
    }

    public function testInvalidIdentityAndAssignmentsAreRefusedBeforeAuthority(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        foreach ([[self::invalidIdentity(), self::values()], [1, ['unknown' => 1]], [1, []]] as [$identity, $assignments]) {
            $attempt = $owner->newAttempt();
            $failure = self::refusal(fn() => (new ReflectionMethod(Bound::class, 'runByIdentity'))->invoke($attempt, $pdo, self::plan(), $identity, $assignments));

            self::assertPackageRefusal($failure, InvalidTransactionConfigurationException::class);
            self::assertNoAccessReceipt($attempt);
            self::assertFalse(Claim::exists($pdo));
        }
    }

    public function testRepeatIsRefusedBeforeAnyCheckAndKeepsTheFirstReceipt(): void
    {
        $pdo = self::pdo();
        $attempt = Owner::strictIdentity($pdo)->newAttempt();
        self::refusal(fn() => $attempt->runByIdentity($pdo, self::plan(), 1, self::values(), Ownership::JoinHost));
        $receipt = $attempt->settlement();

        // The other PDO would be a foreign-binding refusal, and any driver access would be an Error.
        $failure = self::refusal(fn() => $attempt->runByIdentity(self::pdo(), self::plan(), 1, self::values()));

        self::assertPackageRefusal($failure, TransactionLifecycleException::class);
        self::assertSame($receipt, $attempt->settlement());
    }

    public function testBusyForeignLeaseBlocksAnotherAttemptWithoutBeingTouched(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $lease = Claim::acquireLease($pdo, self::registrationOf($owner));
        $attempt = $owner->newAttempt();

        $failure = self::refusal(fn() => $attempt->runByIdentity($pdo, self::plan(), 1, self::values()));

        self::assertPackageRefusal($failure, InvalidTransactionConfigurationException::class);
        self::assertNoAccessReceipt($attempt);
        self::assertTrue(Claim::isLeaseCurrent($pdo, $lease), 'The busy refusal never releases or retires the lease of another operation.');
        Claim::releaseLease($pdo, $lease);
        self::assertFalse(Claim::exists($pdo));
    }

    public function testLegacyClaimBlocksTheOwnerAndIsNeverBypassed(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        Claim::acquire($pdo);
        $attempt = $owner->newAttempt();

        $failure = self::refusal(fn() => $attempt->runByIdentity($pdo, self::plan(), 1, self::values()));

        self::assertPackageRefusal($failure, InvalidTransactionConfigurationException::class);
        self::assertNoAccessReceipt($attempt);
        self::assertTrue(Claim::exists($pdo), 'The opaque legacy claim stays.');
        self::assertFalse($owner->isStopped(), 'An opaque legacy claim is a conflict, not an asserted retirement.');
        Claim::release($pdo);
    }

    public function testLegacyReleaseNeverDropsALeaseOrARetirement(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $lease = Claim::acquireLease($pdo, self::registrationOf($owner));
        Claim::release($pdo);
        self::assertTrue(Claim::isLeaseCurrent($pdo, $lease));
        self::assertTrue(Claim::exists($pdo), 'The legacy trio sees an active lease as a claim.');

        Claim::retireLease($pdo, $lease);
        Claim::release($pdo);
        Claim::releaseLease($pdo, $lease);
        self::assertTrue(Claim::exists($pdo));
        self::assertTrue($owner->isStopped());
        self::assertFalse(Claim::isLeaseCurrent($pdo, $lease));
        self::assertPackageRefusal(self::refusal(fn() => Claim::acquire($pdo)), ProtectedTransactionException::class);
    }

    public function testUncertainFailureAfterAcquisitionRetiresStickyAndKeepsTheFirstThrowable(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();

        // The first driver interaction after the lease is the attribute read of the eligibility check.
        $first = self::refusal(fn() => $attempt->runByIdentity($pdo, self::plan(), 1, self::values()));

        self::assertInstanceOf(Error::class, $first, 'The genuine first Throwable escapes unchanged.');
        $receipt = $attempt->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Disposition::DiscardRequired, $receipt->disposition, 'An uncertain failure never reads as clearance.');
        self::assertSame(Effect::NotRun, $receipt->operationOutcome);
        self::assertSame(Transaction::NotObserved, $receipt->transactionOutcome);
        self::assertTrue($owner->isStopped());
        self::assertTrue(Claim::exists($pdo), 'The connection stays fenced.');

        $record = (new ReflectionProperty(Bound::class, 'terminal'))->getValue($attempt);
        self::assertInstanceOf(MatchedMutationTerminalRecord::class, $record);
        self::assertSame($receipt, $record->settlement);
        self::assertSame($first, $record->first, 'The terminal record keeps the exact first Throwable.');

        // Sticky: a new attempt, a new owner and a collected owner cannot clear it.
        $next = $owner->newAttempt();
        self::assertPackageRefusal(self::refusal(fn() => $next->runByIdentity($pdo, self::plan(), 1, self::values())), InvalidTransactionConfigurationException::class);
        self::assertNoAccessReceipt($next);
        self::assertTrue($owner->isStopped());
        unset($owner, $attempt, $next, $record);
        gc_collect_cycles();
        self::assertPackageRefusal(self::refusal(fn() => Owner::strictIdentity($pdo)), InvalidTransactionConfigurationException::class);
        self::assertTrue(Claim::exists($pdo));
    }

    public function testUnissuedAndConstructorLessObjectsAreRefusedBeforeAnyDriverAccess(): void
    {
        $pdo = self::pdo();
        $attempt = (new ReflectionClass(Bound::class))->newInstanceWithoutConstructor();
        $owner = (new ReflectionClass(Owner::class))->newInstanceWithoutConstructor();

        foreach ([
            fn() => $attempt->runByIdentity($pdo, self::plan(), 1, self::values()),
            fn() => $owner->newAttempt(),
            fn() => $owner->isStopped(),
        ] as $call) {
            self::assertPackageRefusal(self::refusal($call), TransactionLifecycleException::class);
        }
        self::assertNull($attempt->settlement());
        self::assertFalse(Claim::exists($pdo));
    }

    public function testNoConsumerConstructionPathExists(): void
    {
        foreach ([Owner::class, Bound::class] as $class) {
            $constructor = (new ReflectionClass($class))->getConstructor();
            self::assertNotNull($constructor);
            self::assertTrue($constructor->isPrivate(), $class);
            self::assertTrue((new ReflectionClass($class))->getMethod('__clone')->isPrivate(), $class);
        }
    }

    public function testCloneIsRefusedByTheEngineAndSerializationIsRefusedUnconditionally(): void
    {
        $owner = Owner::strictIdentity(self::pdo());
        $attempt = $owner->newAttempt();

        foreach (self::objects($owner, $attempt) as $object) {
            $clone = self::refusal(static fn() => clone($object));
            self::assertInstanceOf(Error::class, $clone);
            self::assertNotInstanceOf(PhpPersistenceExceptionInterface::class, $clone);
            self::assertPackageRefusal(self::refusal(static fn() => serialize($object)), TransactionLifecycleException::class);
        }
        foreach ([Owner::class, Bound::class] as $class) {
            $crafted = 'O:' . strlen($class) . ':"' . $class . '":2:{s:12:"registration";N;s:7:"started";b:0;}';
            self::assertPackageRefusal(self::refusal(static fn() => unserialize($crafted)), TransactionLifecycleException::class);
            $bare = 'O:' . strlen($class) . ':"' . $class . '":0:{}';
            self::assertPackageRefusal(self::refusal(static fn() => unserialize($bare)), TransactionLifecycleException::class);
        }
    }

    public function testRegistryRetainsNeitherConnectionNorOwnerNorFailure(): void
    {
        gc_collect_cycles();
        $baseline = self::trackedConnections();
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        self::refusal(fn() => $attempt->runByIdentity($pdo, self::plan(), 1, self::values()));
        self::assertGreaterThanOrEqual(1, self::trackedConnections());

        $connection = WeakReference::create($pdo);
        $holder = WeakReference::create($owner);
        $attemptReference = WeakReference::create($attempt);
        // The attempt's own record keeps the first Throwable. A debugger-collected stack inside it can pin
        // objects, which says nothing about the registry, so measure the registry without it.
        (new ReflectionProperty(Bound::class, 'terminal'))->setValue($attempt, null);
        unset($owner, $attempt, $pdo);
        gc_collect_cycles();

        self::assertNull($attemptReference->get(), 'No registry value keeps the attempt.');
        self::assertNull($holder->get(), 'No registry value keeps the owner.');
        self::assertNull($connection->get(), 'A retired record never keeps the connection alive.');
        self::assertLessThanOrEqual($baseline, self::trackedConnections(), 'The record vanishes with the connection object.');
    }

    public function testIdleRegistrationVanishesWithItsConnection(): void
    {
        gc_collect_cycles();
        $baseline = self::trackedConnections();
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $connection = WeakReference::create($pdo);
        unset($pdo);
        unset($owner);
        gc_collect_cycles();

        self::assertNull($connection->get());
        self::assertLessThanOrEqual($baseline, self::trackedConnections());
    }

    /**
     * @param class-string $class
     *
     * @return array<string, string>
     */
    private static function shape(string $class): array
    {
        $methods = [];
        foreach ((new ReflectionClass($class))->getMethods() as $method) {
            if ($method->isPublic()) {
                $parameters = [];
                foreach ($method->getParameters() as $parameter) {
                    $type = $parameter->getType();
                    $parameters[] = ($type instanceof ReflectionNamedType ? ($type->allowsNull() && $type->getName() !== 'mixed' ? '?' : '') . $type->getName() : (string) $type)
                        . ' $' . $parameter->getName() . ($parameter->isDefaultValueAvailable() ? ' = null' : '');
                }
                $methods[$method->getName()] = ($method->isStatic() ? 'static ' : '') . '(' . implode(', ', $parameters) . '): ' . str_replace('self', $class, (string) $method->getReturnType());
            }
        }
        ksort($methods);

        return $methods;
    }

    public function testPublicShapeIsExactlyTheApprovedU1Subset(): void
    {
        self::assertSame([
            '__serialize' => '(): array',
            '__unserialize' => '(array $data): void',
            'guardedNonStrictIdentity' => 'static (PDO $pdo): Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner',
            'isStopped' => '(): bool',
            'newAttempt' => '(): Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt',
            'strictIdentity' => 'static (PDO $pdo): Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner',
        ], self::shape(Owner::class));
        self::assertSame([
            '__serialize' => '(): array',
            '__unserialize' => '(array $data): void',
            'runByIdentity' => '(PDO $pdo, Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan $plan, mixed $identity, array $assignments, ?Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum $ownership = null): bool',
            'settlement' => '(): ?Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO',
        ], self::shape(Bound::class));
    }
}
