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
        // One shared counter object: every nested closure increments the same instance, never a by-value copy.
        $ran = new CompositeCallCounter();
        $count = static function () use ($ran): void {
            ++$ran->calls;
        };
        foreach ([
            static fn() => $owner->scope($count),
            static fn() => $owner->hostWork($count),
            static fn() => $owner->stopAfterCompositeFailure(new LogicException('x'), $count),
        ] as $call) {
            $refused = self::refusal($call);
            self::assertInstanceOf(TransactionLifecycleException::class, $refused);
            self::assertInstanceOf(PhpPersistenceExceptionInterface::class, $refused);
        }
        self::assertSame(0, $ran->calls, 'No callback ran.');
        $count();
        self::assertSame(1, $ran->calls, 'Control: the shared counter observes a real invocation.');
    }

    public function testHostWorkAndACompositeStopOutsideAnyScopeAreRefusedInMemoryAndChangeNothing(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $ran = new CompositeCallCounter();
        $count = static function () use ($ran): void {
            ++$ran->calls;
        };
        self::assertInstanceOf(TransactionLifecycleException::class, self::refusal(static fn() => $owner->hostWork($count)));
        self::assertInstanceOf(TransactionLifecycleException::class, self::refusal(static fn() => $owner->stopAfterCompositeFailure(new LogicException('x'), $count)));
        self::assertSame(0, $ran->calls);
        self::assertFalse($owner->isStopped(), 'A misuse outside a scope records no stop.');
        self::assertFalse(Claim::exists($pdo), 'No lease was taken.');
    }

    public function testAnUnprovenBasicScopeAdmissionKeepsTheEngineErrorStopsTheResourceAndRunsNothing(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $ran = new CompositeCallCounter();
        $first = self::refusal(static fn() => $owner->scope(static function () use ($ran): void {
            ++$ran->calls;
        }));
        self::assertInstanceOf(Error::class, $first, 'A genuine engine Error is never wrapped.');
        self::assertSame(0, $ran->calls, 'The callback never ran: admission failed first.');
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
        self::assertTrue(Claim::openFrame($pdo, $basic, true), 'A Basic scope opens in its admission proof phase.');
        self::assertTrue(Claim::isProofGateOpen($pdo, $basic));
        self::assertFalse(Claim::isFrameGateOpen($pdo, $basic), 'No work starts during the admission proof.');
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::refusal(static fn() => Claim::acquireChildLease($pdo, $registration)), 'No operation during admission.');
        self::assertTrue(Claim::beginWork($pdo, $basic));
        self::assertFalse(Claim::openFrame($pdo, new Frame(false, false, $lease)), 'Scopes never overlap.');
        self::assertFalse(Claim::parentRelation($pdo, $registration), 'Basic: Owned operations under the scope lease.');
        self::assertSame($basic, Claim::currentFrame($pdo, $registration));
        self::assertFalse(Claim::enterRootCallback($pdo, $lease), 'A root cannot run inside a Basic scope.');
        self::assertNull(Claim::acquireScopeLease($pdo, $basic), 'A Basic scope takes no subordinate scope.');

        $child = Claim::acquireChildLease($pdo, $registration);
        self::assertSame($child, $basic->operation, 'The operation lease is bound to its exact frame.');
        self::assertTrue(Claim::isChildLeaseCurrent($pdo, $child));
        self::assertFalse(Claim::isFrameGateOpen($pdo, $basic), 'The scope sends nothing while its operation is pending.');
        self::assertFalse(Claim::enterProof($pdo, $basic), 'No handback proof while an operation is pending.');
        self::assertTrue(Claim::releaseChildLease($pdo, $child));
        self::assertTrue(Claim::isLeaseCurrent($pdo, $lease), 'The operation handback leaves the scope lease held.');
        self::assertTrue(Claim::isFrameGateOpen($pdo, $basic));

        self::assertFalse(Claim::handBackFrame($pdo, $basic), 'A frame hands back only from its proof phase.');
        self::assertTrue(Claim::enterProof($pdo, $basic));
        self::assertTrue(Claim::handBackFrame($pdo, $basic));
        self::assertNull(Claim::currentFrame($pdo, $registration));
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
        self::assertTrue(Claim::enterProof($pdo, $scope));
        self::assertSame($scope, Claim::currentFrame($pdo, $registration), 'The root is not restored before the scope proof and handback finish.');
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::refusal(static fn() => Claim::acquireChildLease($pdo, $registration)), 'No child during the scope handback proof.');
        self::assertFalse(Claim::enterHostWork($pdo, $rootFrame), 'The root frame is not current during the scope proof.');
        self::assertTrue(Claim::handBackFrame($pdo, $scope), 'The scope handback releases only its own lease.');
        self::assertSame($rootFrame, Claim::currentFrame($pdo, $registration), 'The root frame is current again only after the handback.');
        self::assertTrue(Claim::isFrameGateOpen($pdo, $rootFrame));
        Claim::leaveRootCallback($pdo, $root);
        self::assertTrue(Claim::isRootGateOpen($pdo, $root), 'The root lease is still held and its gate open.');
        self::assertTrue(Claim::releaseLease($pdo, $root));
    }

    public function testTheCleanupCandidateIsOneUseExactBoundToItsOperationAndInvalidatedByAnyLaterWork(): void
    {
        $pdo = self::pdo();
        $registration = self::registered($pdo);
        $lease = Claim::acquireLease($pdo, $registration);
        $frame = new Frame(false, false, $lease);
        self::assertTrue(Claim::openFrame($pdo, $frame));
        $first = new LogicException('first');
        $offer = static function () use ($pdo, $registration, $first): void {
            $operation = Claim::acquireChildLease($pdo, $registration);
            self::assertTrue(Claim::releaseChildLease($pdo, $operation));
            Claim::offerCandidate($pdo, $operation, $first);
        };

        $offer();
        self::assertFalse(Claim::enterCleanup($pdo, $frame, new LogicException('first')), 'A look-alike is never the first.');
        self::assertFalse(Claim::enterCleanup($pdo, $frame, $first), 'Any assessment consumes the candidate.');

        $stale = Claim::acquireChildLease($pdo, $registration);
        self::assertTrue(Claim::releaseChildLease($pdo, $stale));
        Claim::offerCandidate($pdo, $stale, null);
        Claim::offerCandidate($pdo, $stale, $first);
        self::assertFalse(Claim::enterCleanup($pdo, $frame, $first), 'A stale operation lease offers nothing.');

        $offer();
        self::assertTrue(Claim::enterHostWork($pdo, $frame));
        self::assertFalse(Claim::enterCleanup($pdo, $frame, $first), 'Later hostWork invalidates it.');
        self::assertTrue(Claim::finishHostWork($pdo, $frame), 'A returned hostWork moves straight into its boundary proof.');
        self::assertTrue(Claim::isPhaseBusy($pdo), 'The proof is a pending phase.');
        self::assertTrue(Claim::leaveProof($pdo, $frame));

        $offer();
        Claim::releaseChildLease($pdo, Claim::acquireChildLease($pdo, $registration));
        self::assertFalse(Claim::enterCleanup($pdo, $frame, $first), 'A later operation invalidates it.');

        $offer();
        Claim::beginOperation($pdo, $registration);
        self::assertFalse(Claim::enterCleanup($pdo, $frame, $first), 'A later invocation invalidates it even before any lease.');

        $offer();
        self::assertTrue(Claim::enterCleanup($pdo, $frame, $first), 'The exact current candidate opens the window once.');
        self::assertTrue(Claim::isPhaseBusy($pdo));
        self::assertFalse(Claim::isFrameGateOpen($pdo, $frame), 'CleanupOnly closes every participating gate.');
        self::assertFalse(Claim::enterHostWork($pdo, $frame));
        self::assertFalse(Claim::enterProof($pdo, $frame));
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::refusal(static fn() => Claim::acquireChildLease($pdo, $registration)));
        Claim::leaveCleanup($pdo, $frame);
        $offer();
        self::assertFalse(Claim::enterCleanup($pdo, $frame, $first), 'One cleanup window per frame.');

        Claim::stopAuthority($pdo);
        $other = new Frame(false, false, $lease);
        self::assertFalse(Claim::enterCleanup($pdo, $other, $first), 'A frame that is not current is never eligible.');
        self::assertFalse(Claim::enterHostWork($pdo, $frame), 'A stopped resource takes no hostWork.');
        Claim::closeFrame($pdo, $frame);
        self::assertTrue(Claim::retireLease($pdo, $lease));
    }

    public function testClosingAFrameNeverErasesPendingHostWorkCleanupOrProof(): void
    {
        foreach (['hostWork', 'cleanup', 'proof', 'child'] as $pending) {
            $pdo = self::pdo();
            $registration = self::registered($pdo);
            $lease = Claim::acquireLease($pdo, $registration);
            $frame = new Frame(false, false, $lease);
            self::assertTrue(Claim::openFrame($pdo, $frame));
            $first = new LogicException('first');
            $operation = Claim::acquireChildLease($pdo, $registration);
            if ($pending !== 'child') {
                self::assertTrue(Claim::releaseChildLease($pdo, $operation));
                Claim::offerCandidate($pdo, $operation, $first);
            }
            self::assertTrue(match ($pending) {
                'hostWork' => Claim::enterHostWork($pdo, $frame),
                'cleanup' => Claim::enterCleanup($pdo, $frame, $first),
                'proof' => Claim::enterProof($pdo, $frame),
                'child' => true,
            }, $pending);

            Claim::closeFrame($pdo, $frame);
            self::assertTrue(Claim::isPhaseBusy($pdo), "Pending $pending stays pending after the frame closed.");
            self::assertFalse(Claim::isFrameGateOpen($pdo, $frame), $pending);
            self::assertFalse(Claim::isProofGateOpen($pdo, $frame), $pending);
            self::assertFalse(Claim::handBackFrame($pdo, $frame), "No clean handback is reported while $pending is unfinished.");
            self::assertFalse(Claim::enterProof($pdo, $frame), $pending);
            self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::refusal(static fn() => Claim::acquireChildLease($pdo, $registration)), $pending);
            self::assertTrue(Claim::exists($pdo), 'The lease is still held: nothing was handed back.');
        }
    }

    public function testTheRegistryRetainsNeitherTheFrameNorItsThrowables(): void
    {
        $pdo = self::pdo();
        $registration = self::registered($pdo);
        $lease = Claim::acquireLease($pdo, $registration);
        $frame = new Frame(false, false, $lease);
        self::assertTrue(Claim::openFrame($pdo, $frame));
        $first = new LogicException('first');
        $operation = Claim::acquireChildLease($pdo, $registration);
        self::assertTrue(Claim::releaseChildLease($pdo, $operation));
        Claim::offerCandidate($pdo, $operation, $first);
        self::assertSame($first, $frame->candidate);
        Claim::noteStopCause($pdo, $first);
        $weak = [WeakReference::create($frame), WeakReference::create($first)];
        unset($frame, $first);
        gc_collect_cycles();
        foreach ($weak as $reference) {
            self::assertNull($reference->get(), 'Once the test drops its own references, the weak registry alone keeps neither the frame nor its Throwables alive.');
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
