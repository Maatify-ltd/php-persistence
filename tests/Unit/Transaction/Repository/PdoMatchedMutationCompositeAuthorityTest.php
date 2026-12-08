<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Error;
use LogicException;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationOwnerRegistration;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationResourceFrame as Frame;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim as Claim;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;
use WeakReference;

/**
 * Resource scopes, trusted Host work and the bounded composite stop (#132 S1-U4), in memory and without a database.
 *
 * Every connection is a constructor-less native PDO: any driver access raises an engine Error, so a package refusal
 * raised first proves the refusal was made in memory with no driver interaction. The registry transitions are driven
 * directly; the real-engine composites are in the Integration suite.
 */
final class PdoMatchedMutationCompositeAuthorityTest extends TestCase
{
    private static function pdo(): PDO
    {
        return (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
    }

    private static function registered(PDO $pdo): MatchedMutationOwnerRegistration
    {
        $registration = new MatchedMutationOwnerRegistration($pdo, false);
        Claim::register($pdo, $registration);

        return $registration;
    }

    /** @param callable(): mixed $call */
    private static function refusal(callable $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $refused) {
            return $refused;
        }
        self::fail('The call was expected to be refused.');
    }

    public function testAnUnissuedOwnerRefusesEveryNewMethodWithTheLifecycleException(): void
    {
        $owner = (new ReflectionClass(Owner::class))->newInstanceWithoutConstructor();
        $ran = 0;
        foreach ([
            static fn() => $owner->scope(static function () use (&$ran): void {
                ++$ran;
            }),
            static fn() => $owner->hostWork(static function () use (&$ran): void {
                ++$ran;
            }),
            static fn() => $owner->stopAfterCompositeFailure(new LogicException('x'), static function () use (&$ran): void {
                ++$ran;
            }),
        ] as $call) {
            $refused = self::refusal($call);
            self::assertInstanceOf(TransactionLifecycleException::class, $refused);
            self::assertInstanceOf(PhpPersistenceExceptionInterface::class, $refused);
        }
        self::assertSame(0, $ran, 'No callback ran.');
    }

    public function testHostWorkAndACompositeStopOutsideAnyScopeAreRefusedInMemoryAndChangeNothing(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $ran = 0;
        self::assertInstanceOf(TransactionLifecycleException::class, self::refusal(static fn() => $owner->hostWork(static function () use (&$ran): void {
            ++$ran;
        })));
        self::assertInstanceOf(TransactionLifecycleException::class, self::refusal(static fn() => $owner->stopAfterCompositeFailure(new LogicException('x'), static function () use (&$ran): void {
            ++$ran;
        })));
        self::assertSame(0, $ran);
        self::assertFalse($owner->isStopped(), 'A misuse outside a scope records no stop.');
        self::assertFalse(Claim::exists($pdo), 'No lease was taken.');
    }

    public function testAnUnprovenBasicScopeAdmissionKeepsTheEngineErrorStopsTheResourceAndRunsNothing(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $ran = 0;
        $first = self::refusal(static fn() => $owner->scope(static function () use (&$ran): void {
            ++$ran;
        }));
        self::assertInstanceOf(Error::class, $first, 'A genuine engine Error is never wrapped.');
        self::assertSame(0, $ran, 'The callback never ran: admission failed first.');
        self::assertTrue($owner->isStopped(), 'An unproven admission probe stops the resource.');
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::refusal(static fn() => $owner->scope(static fn(): int => 1)), 'A stopped connection takes no new scope, from memory alone.');
    }

    public function testABasicScopeFrameIsTheParentOfOwnedOperationsAndARootFrameOfJoiningOnes(): void
    {
        $pdo = self::pdo();
        $registration = self::registered($pdo);
        self::assertNull(Claim::parentRelation($pdo, $registration), 'No frame: a top-level Basic attempt.');

        $lease = Claim::acquireLease($pdo, $registration);
        $basic = new Frame(false, false, $lease);
        self::assertTrue(Claim::openFrame($pdo, $basic));
        self::assertFalse(Claim::openFrame($pdo, new Frame(false, false, $lease)), 'Scopes never overlap.');
        self::assertFalse(Claim::parentRelation($pdo, $registration), 'Basic: Owned operations under the scope lease.');
        self::assertSame($basic, Claim::currentFrame($pdo, $registration));
        self::assertFalse(Claim::enterRootCallback($pdo, $lease), 'A root cannot run inside a Basic scope.');
        self::assertNull(Claim::acquireScopeLease($pdo, $basic), 'A Basic scope takes no subordinate scope.');

        $child = Claim::acquireChildLease($pdo, $registration);
        self::assertTrue(Claim::isChildLeaseCurrent($pdo, $child));
        self::assertFalse(Claim::isFrameGateOpen($pdo, $basic), 'The scope sends nothing while its operation is pending.');
        self::assertTrue(Claim::releaseChildLease($pdo, $child));
        self::assertTrue(Claim::isLeaseCurrent($pdo, $lease), 'The operation handback leaves the scope lease held.');
        self::assertTrue(Claim::isFrameGateOpen($pdo, $basic));

        Claim::closeFrame($pdo, $basic);
        self::assertNull(Claim::currentFrame($pdo, $registration));
        self::assertTrue(Claim::releaseLease($pdo, $lease));
        self::assertFalse(Claim::exists($pdo));

        $root = Claim::acquireLease($pdo, $registration);
        $rootFrame = new Frame(true, false, $root);
        self::assertTrue(Claim::enterRootCallback($pdo, $root, $rootFrame));
        self::assertTrue(Claim::parentRelation($pdo, $registration), 'Inside a root: JoinHost operations.');
        $scopeLease = Claim::acquireScopeLease($pdo, $rootFrame);
        self::assertNotNull($scopeLease);
        $scope = new Frame(true, true, $scopeLease, $rootFrame);
        self::assertTrue(Claim::openFrame($pdo, $scope));
        self::assertTrue(Claim::parentRelation($pdo, $registration));
        self::assertNull(Claim::acquireScopeLease($pdo, $rootFrame), 'One subordinate scope at a time.');
        self::assertFalse(Claim::isRootGateOpen($pdo, $root));
        Claim::closeFrame($pdo, $scope);
        self::assertSame($rootFrame, Claim::currentFrame($pdo, $registration), 'The root frame is current again.');
        Claim::leaveRootCallback($pdo, $root);
        self::assertFalse(Claim::isRootGateOpen($pdo, $root), 'A pending subordinate scope keeps the root gate closed.');
        self::assertFalse(Claim::releaseScopeLease($pdo, $root), 'A root token never settles a scope.');
        self::assertTrue(Claim::releaseScopeLease($pdo, $scopeLease), 'The scope handback releases only its own lease.');
        self::assertTrue(Claim::isRootGateOpen($pdo, $root), 'The root lease is still held and its gate open.');
        self::assertTrue(Claim::releaseLease($pdo, $root));
    }

    public function testTheCleanupCandidateIsOneUseExactAndInvalidatedByAnyLaterWork(): void
    {
        $pdo = self::pdo();
        $registration = self::registered($pdo);
        $lease = Claim::acquireLease($pdo, $registration);
        $frame = new Frame(false, false, $lease);
        self::assertTrue(Claim::openFrame($pdo, $frame));
        $first = new LogicException('first');

        Claim::offerCandidate($pdo, $first);
        self::assertFalse(Claim::enterCleanup($pdo, $frame, new LogicException('first')), 'A look-alike is never the first.');
        self::assertFalse(Claim::enterCleanup($pdo, $frame, $first), 'Any assessment consumes the candidate.');

        Claim::offerCandidate($pdo, $first);
        self::assertTrue(Claim::enterHostWork($pdo, $frame));
        Claim::leaveHostWork($pdo, $frame);
        self::assertFalse(Claim::enterCleanup($pdo, $frame, $first), 'Later hostWork invalidates it.');

        Claim::offerCandidate($pdo, $first);
        Claim::releaseChildLease($pdo, Claim::acquireChildLease($pdo, $registration));
        self::assertFalse(Claim::enterCleanup($pdo, $frame, $first), 'A later operation invalidates it.');

        Claim::offerCandidate($pdo, $first);
        self::assertTrue(Claim::enterCleanup($pdo, $frame, $first), 'The exact current candidate opens the window once.');
        self::assertTrue(Claim::isPhaseBusy($pdo));
        self::assertFalse(Claim::isFrameGateOpen($pdo, $frame), 'CleanupOnly closes every participating gate.');
        self::assertFalse(Claim::enterHostWork($pdo, $frame));
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::refusal(static fn() => Claim::acquireChildLease($pdo, $registration)));
        Claim::leaveCleanup($pdo, $frame);
        Claim::offerCandidate($pdo, $first);
        self::assertFalse(Claim::enterCleanup($pdo, $frame, $first), 'One cleanup window per frame.');

        Claim::offerCandidate($pdo, $first);
        Claim::stopAuthority($pdo);
        $other = new Frame(false, false, $lease);
        self::assertFalse(Claim::enterCleanup($pdo, $other, $first), 'A frame that is not current is never eligible.');
        self::assertFalse(Claim::enterHostWork($pdo, $frame), 'A stopped resource takes no hostWork.');
        Claim::closeFrame($pdo, $frame);
        self::assertTrue(Claim::retireLease($pdo, $lease));
    }

    public function testTheRegistryRetainsNeitherTheFrameNorItsThrowables(): void
    {
        $pdo = self::pdo();
        $registration = self::registered($pdo);
        $lease = Claim::acquireLease($pdo, $registration);
        $frame = new Frame(false, false, $lease);
        self::assertTrue(Claim::openFrame($pdo, $frame));
        $first = new LogicException('first');
        Claim::offerCandidate($pdo, $first);
        Claim::noteStopCause($pdo, $first);
        $weak = [WeakReference::create($frame), WeakReference::create($first)];
        unset($frame, $first);
        gc_collect_cycles();
        foreach ($weak as $reference) {
            self::assertNull($reference->get(), 'Only the owning call frame keeps a frame and its Throwables alive.');
        }
        self::assertNull(Claim::currentFrame($pdo, $registration), 'A vanished frame is no parent.');
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::refusal(static fn() => Claim::acquireChildLease($pdo, $registration)), 'Without its frame no operation can join the lease.');
        self::assertTrue(Claim::isLeaseCurrent($pdo, $lease), 'The lease itself is never released by garbage collection.');
    }

    public function testLegacyCallersSeeAScopeLeaseAsAClaimAndCannotClearIt(): void
    {
        $pdo = self::pdo();
        $registration = self::registered($pdo);
        $lease = Claim::acquireLease($pdo, $registration);
        self::assertTrue(Claim::openFrame($pdo, new Frame(false, false, $lease)));
        self::assertTrue(Claim::exists($pdo));
        Claim::release($pdo);
        self::assertTrue(Claim::exists($pdo), 'The legacy release never drops a scope lease.');
        self::assertTrue(Claim::isLeaseCurrent($pdo, $lease));
    }
}
