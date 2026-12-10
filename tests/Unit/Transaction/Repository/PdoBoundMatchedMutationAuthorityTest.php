<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Error;
use LogicException;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\ProtectedTransactionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationOwnerRegistration;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationTerminalRecord;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt as Bound;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim as Claim;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionLease;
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

    /**
     * The production graph with the terminal record intact: the attempt keeps its own first Throwable, the
     * registry keeps nothing. Argument capture is disabled in traces so only the package's own references
     * remain; an attached debugger that retains Throwables or frames is an environment artifact, not a registry
     * leak, and is why this runs with the debugger off exactly as the CI does.
     */
    public function testRegistryRetainsNeitherConnectionNorOwnerNorFailureWithTheTerminalRecordIntact(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '1');
        try {
            gc_collect_cycles();
            $baseline = self::trackedConnections();
            $pdo = self::pdo();
            $owner = Owner::strictIdentity($pdo);
            $attempt = $owner->newAttempt();
            $thrown = self::refusal(fn() => $attempt->runByIdentity($pdo, self::plan(), 1, self::values()));
            self::assertInstanceOf(Error::class, $thrown);
            self::assertNotNull($attempt->settlement());
            $record = (new ReflectionProperty(Bound::class, 'terminal'))->getValue($attempt);
            self::assertInstanceOf(MatchedMutationTerminalRecord::class, $record);
            self::assertSame($thrown, $record->first, 'The terminal record is intact and holds the first Throwable.');
            self::assertGreaterThanOrEqual(1, self::trackedConnections());

            $weak = [
                'connection' => WeakReference::create($pdo),
                'owner' => WeakReference::create($owner),
                'attempt' => WeakReference::create($attempt),
                'throwable' => WeakReference::create($thrown),
            ];
            unset($owner, $attempt, $record, $thrown, $pdo);
            gc_collect_cycles();

            foreach ($weak as $name => $reference) {
                self::assertNull($reference->get(), "No registry value keeps the $name.");
            }
            self::assertLessThanOrEqual($baseline, self::trackedConnections(), 'The record vanishes with the connection object.');
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '0' : $previous);
        }
    }

    public function testAnUnsettledActiveLeaseKeepsBlockingAfterOwnerAndAttemptAreGone(): void
    {
        $pdo = self::pdo();
        $registration = new MatchedMutationOwnerRegistration($pdo, false);
        Claim::register($pdo, $registration);
        $leaseReference = WeakReference::create(Claim::acquireLease($pdo, $registration));
        unset($registration);
        gc_collect_cycles();

        self::assertTrue(Claim::exists($pdo), 'An active lease is a claim even when its owner is gone.');
        self::assertNotNull($leaseReference->get(), 'The registry keeps the unsettled lease for the PDO object\'s life.');
        self::assertPackageRefusal(self::refusal(fn() => Owner::strictIdentity($pdo)), InvalidTransactionConfigurationException::class);
        self::assertPackageRefusal(self::refusal(fn() => Claim::acquire($pdo)), ProtectedTransactionException::class);
        Claim::release($pdo);
        self::assertTrue(Claim::exists($pdo), 'The legacy release never drops a lease.');
    }

    public function testHandoffTransitionsAreExplicitAndFailClosedForMissingStaleAndForeignLeases(): void
    {
        $pdo = self::pdo();
        $registration = new MatchedMutationOwnerRegistration($pdo, false);
        Claim::register($pdo, $registration);
        $lease = Claim::acquireLease($pdo, $registration);

        self::assertFalse(Claim::releaseLease($pdo, new \Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionLease()), 'A foreign lease changes nothing.');
        self::assertFalse(Claim::retireLease($pdo, new \Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionLease()));
        self::assertTrue(Claim::isLeaseCurrent($pdo, $lease), 'The foreign handoff attempts did not touch the real lease.');
        self::assertTrue(Claim::retireLease($pdo, $lease));
        self::assertFalse(Claim::retireLease($pdo, $lease), 'A stale lease cannot hand off twice.');
        self::assertFalse(Claim::releaseLease($pdo, $lease), 'A retired connection is never released.');
        self::assertTrue(Claim::isRetiredBy($pdo, $registration));
        self::assertFalse(Claim::releaseLease(self::pdo(), $lease), 'A connection without a record has nothing to hand off.');
    }

    /**
     * Drives the attempt's actual terminal handoff with a settled engine result and a chosen first Throwable.
     * Memory only: the connection is never touched.
     */
    private static function handOff(Bound $attempt, Owner $owner, PDO $pdo, TransactionConnectionLease $lease, ?Throwable $first): void
    {
        $settlement = new MatchedMutationSettlementDTO(Effect::Committed, Transaction::Committed, Disposition::IdleConfirmed, null, null, null);
        (new ReflectionMethod(Bound::class, 'handOff'))->invoke($attempt, self::registrationOf($owner), $pdo, $lease, false, $settlement, $first);
    }

    private static function terminal(Bound $attempt): MatchedMutationTerminalRecord
    {
        $record = (new ReflectionProperty(Bound::class, 'terminal'))->getValue($attempt);
        self::assertInstanceOf(MatchedMutationTerminalRecord::class, $record);

        return $record;
    }

    public function testAuthenticHandoffOfAConfirmedIdleResultReleasesAndReturnsNormally(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $lease = Claim::acquireLease($pdo, self::registrationOf($owner));

        self::handOff($attempt, $owner, $pdo, $lease, null);

        self::assertSame(Disposition::IdleConfirmed, self::terminal($attempt)->settlement->disposition);
        self::assertFalse(Claim::exists($pdo), 'Exactly this lease was released.');
        self::assertFalse($owner->isStopped());
    }

    private static function loseRecord(PDO $pdo): void
    {
        $claims = (new ReflectionProperty(Claim::class, 'claims'))->getValue();
        self::assertInstanceOf(\WeakMap::class, $claims);
        unset($claims[$pdo]); // The authority record vanished before the handoff.
    }

    public function testNormalResultWithAMissingLeaseIsNeverANormalSuccessAndFailsClosed(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $lease = Claim::acquireLease($pdo, self::registrationOf($owner));
        self::loseRecord($pdo);

        $failure = self::refusal(static fn() => self::handOff($attempt, $owner, $pdo, $lease, null));

        self::assertPackageRefusal($failure, TransactionExecutionException::class);
        $record = self::terminal($attempt);
        self::assertSame($failure, $record->first, 'The terminal record holds the exact Throwable that was thrown.');
        self::assertSame(Disposition::DiscardRequired, $record->settlement->disposition, 'Missing handoff never reads as clearance.');
        self::assertSame(Effect::Committed, $record->settlement->operationOutcome, 'Confirmed COMMIT facts are preserved.');
        self::assertSame(Transaction::Committed, $record->settlement->transactionOutcome);
        self::assertSame($record->settlement, $attempt->settlement());
        self::assertTrue($owner->isStopped());
        self::assertTrue(Claim::exists($pdo), 'The restriction is a sticky record of this registry, not a lease.');
        self::assertFalse(Claim::isLeaseCurrent($pdo, $lease), 'No lease was created or kept for anyone.');
    }

    public function testStopSurvivesTheLossOfTheRecordAndTheOwnerAfterCollection(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $lease = Claim::acquireLease($pdo, self::registrationOf($owner));
        self::loseRecord($pdo);
        self::refusal(static fn() => self::handOff($attempt, $owner, $pdo, $lease, null));
        unset($owner, $attempt, $lease);
        gc_collect_cycles();

        self::assertPackageRefusal(self::refusal(fn() => Owner::strictIdentity($pdo)), InvalidTransactionConfigurationException::class);
        self::assertPackageRefusal(self::refusal(fn() => Owner::guardedNonStrictIdentity($pdo)), InvalidTransactionConfigurationException::class);
        self::assertTrue(Claim::exists($pdo), 'No new owner can register on an unsettled connection.');
    }

    public function testStopOfAStaleLeaseStaysAfterTheCurrentHolderEndsAndBindsEarlierAttempts(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $earlier = $owner->newAttempt(); // Issued before the loss.
        $registration = self::registrationOf($owner);
        $stale = Claim::acquireLease($pdo, $registration);
        self::assertTrue(Claim::releaseLease($pdo, $stale));
        $current = Claim::acquireLease($pdo, $registration); // A later holder owns the connection now.

        self::assertPackageRefusal(self::refusal(static fn() => self::handOff($attempt, $owner, $pdo, $stale, null)), TransactionExecutionException::class);

        self::assertFalse(Claim::isLeaseCurrent($pdo, $current), 'The token is kept, but a stopped resource grants no driver clearance.');
        self::assertFalse(Claim::isRetiredBy($pdo, $registration), 'No retirement was applied on behalf of a stale lease.');
        self::assertTrue(Claim::releaseLease($pdo, $current), 'The other holder\'s token was untouched and it can still hand it back in memory.');
        self::assertTrue($owner->isStopped());
        self::assertTrue(Claim::exists($pdo), 'The sticky stop remains after the current holder ends.');
        self::assertPackageRefusal(self::refusal(fn() => Claim::acquireLease($pdo, $registration)), InvalidTransactionConfigurationException::class);
        // The stopped owner is refused in memory before any driver call, for an attempt issued before the loss as well.
        self::assertPackageRefusal(self::refusal(fn() => $earlier->runByIdentity($pdo, self::plan(), 1, self::values())), InvalidTransactionConfigurationException::class);
        self::assertNoAccessReceipt($earlier);
        self::assertPackageRefusal(self::refusal(fn() => $owner->newAttempt()->runByIdentity($pdo, self::plan(), 1, self::values())), InvalidTransactionConfigurationException::class);
    }

    public function testStopRefusesDriverClearanceEvenForTheCurrentTokenAndEveryOwnerObservesIt(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $lease = Claim::acquireLease($pdo, self::registrationOf($owner));
        self::assertTrue(Claim::isLeaseCurrent($pdo, $lease));
        self::assertFalse($owner->isStopped());

        Claim::stopAuthority($pdo); // Recorded by another registration's lost authority.

        self::assertFalse(Claim::isLeaseCurrent($pdo, $lease), 'The driver gate refuses the current token of a stopped resource.');
        self::assertTrue($owner->isStopped(), 'The owner observes the stop recorded for its connection by anyone.');
        self::assertTrue(Claim::releaseLease($pdo, $lease), 'The holder can still end its own possession in memory.');
        self::assertTrue(Claim::exists($pdo), 'The stop outlives the handback.');
        self::assertTrue($owner->isStopped());
    }

    public function testCurrentHolderFinalizingUnderAnExistingStopNeverPublishesClearance(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $lease = Claim::acquireLease($pdo, self::registrationOf($owner));
        Claim::stopAuthority($pdo); // The stop was recorded after the last driver call, before finalization.

        $failure = self::refusal(static fn() => self::handOff($attempt, $owner, $pdo, $lease, null));

        self::assertPackageRefusal($failure, TransactionExecutionException::class);
        $record = self::terminal($attempt);
        self::assertSame($failure, $record->first);
        self::assertSame(Disposition::DiscardRequired, $record->settlement->disposition, 'No IdleConfirmed under a stop.');
        self::assertSame(Effect::Committed, $record->settlement->operationOutcome, 'Acknowledged COMMIT facts stay.');
        self::assertSame(Transaction::Committed, $record->settlement->transactionOutcome);
        self::assertFalse(Claim::releaseLease($pdo, $lease), 'The handoff itself ended the possession: no live token is left to release.');
        self::assertFalse(Claim::isRetiredBy($pdo, self::registrationOf($owner)), 'A stop is not a retirement.');
        self::assertTrue(Claim::isStopped($pdo), 'The sticky restriction remains after the handback.');
        self::assertTrue($owner->isStopped());
        self::assertPackageRefusal(self::refusal(fn() => Claim::acquireLease($pdo, self::registrationOf($owner))), InvalidTransactionConfigurationException::class);
    }

    public function testAHandoffOnlyFailureCarriesLibraryEvidenceWithTheSameCommittedFacts(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $lease = Claim::acquireLease($pdo, self::registrationOf($owner));
        Claim::stopAuthority($pdo);

        $failure = self::refusal(static fn() => self::handOff($attempt, $owner, $pdo, $lease, null));

        $record = self::terminal($attempt);
        $evidence = $record->evidence;
        self::assertNotNull($evidence);
        self::assertSame(\Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum::LibraryDetected, $evidence->source);
        self::assertSame(\Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum::TerminalHandoff, $evidence->site);
        self::assertNull($evidence->sqlState);
        self::assertNull($evidence->driverCode);
        self::assertNull($evidence->preCallErrorMode);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        self::assertSame($record->settlement, $evidence->settlement, 'The same final receipt object.');
        self::assertSame(Effect::Committed, $evidence->settlement->operationOutcome, 'The acknowledged COMMIT facts stay.');
        self::assertSame(Transaction::Committed, $evidence->settlement->transactionOutcome);
        self::assertSame(Disposition::DiscardRequired, $evidence->settlement->disposition);
        self::assertSame($evidence, $owner->failureOf($attempt, $failure), 'Only the exact handoff Throwable reads it.');
        self::assertNull($owner->failureOf($attempt, new \RuntimeException('another')));
    }

    public function testCurrentHolderFinalizingUnderAnExistingStopKeepsTheExactFirstThrowable(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $lease = Claim::acquireLease($pdo, self::registrationOf($owner));
        Claim::stopAuthority($pdo);
        $first = new \RuntimeException('first');

        self::handOff($attempt, $owner, $pdo, $lease, $first);

        self::assertSame($first, self::terminal($attempt)->first);
        self::assertSame(Disposition::DiscardRequired, self::terminal($attempt)->settlement->disposition);
        self::assertTrue(Claim::isStopped($pdo));
    }

    public function testMissingHandoffKeepsTheExactFirstThrowableAndDoesNotReplaceIt(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $lease = Claim::acquireLease($pdo, self::registrationOf($owner));
        self::loseRecord($pdo);
        $first = new \RuntimeException('first');

        self::handOff($attempt, $owner, $pdo, $lease, $first);

        self::assertSame($first, self::terminal($attempt)->first, 'The first Throwable is kept by exact identity; the caller rethrows it.');
        self::assertSame(Disposition::DiscardRequired, self::terminal($attempt)->settlement->disposition);
        self::assertTrue($owner->isStopped());
        self::assertTrue(Claim::exists($pdo));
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
                        . ' $' . $parameter->getName() . ($parameter->isDefaultValueAvailable() ? ' = ' . var_export($parameter->getDefaultValue(), true) : '');
                }
                $methods[$method->getName()] = ($method->isStatic() ? 'static ' : '') . '(' . implode(', ', $parameters) . '): ' . str_replace('self', $class, (string) $method->getReturnType());
            }
        }
        ksort($methods);

        return $methods;
    }

    public function testPublicShapeIsExactlyTheApprovedBoundSurface(): void
    {
        self::assertSame([
            '__serialize' => '(): array',
            '__unserialize' => '(array $data): void',
            'failureOf' => '(Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt $attempt, Throwable $failure): ?Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO',
            'guardedNonStrictIdentity' => 'static (PDO $pdo): Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner',
            'hostWork' => '(callable $work): mixed',
            'isStopped' => '(): bool',
            'newAttempt' => '(): Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt',
            'newTransaction' => '(): Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationTransaction',
            'scope' => '(callable $work): mixed',
            'stopAfterCompositeFailure' => '(Throwable $first, ?callable $cleanup = NULL): void',
            'strictIdentity' => 'static (PDO $pdo): Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner',
        ], self::shape(Owner::class));
        self::assertSame([
            '__serialize' => '(): array',
            '__unserialize' => '(array $data): void',
            'runByIdentity' => '(PDO $pdo, Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan $plan, mixed $identity, array $assignments, ?Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum $ownership = NULL): bool',
            'runByIntegerLookup' => '(PDO $pdo, Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan $plan, mixed $identity, array $assignments, ?Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum $ownership = NULL): bool',
            'settlement' => '(): ?Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO',
        ], self::shape(Bound::class));
    }
}
