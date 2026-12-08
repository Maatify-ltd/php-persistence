<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Error;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationOwnerRegistration;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationTransaction as Root;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\Repository\TransactionAttemptConnection;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim as Claim;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;

/**
 * Root/child authority of the bound matched transaction (#132 S1-U3), in memory and without a database.
 *
 * Every connection is a constructor-less native PDO: any driver access raises an Error, so a package refusal that
 * is raised first proves that the refusal was made in memory with no driver interaction. Scripted, not real
 * driver evidence: the real-engine proof is in the Integration suite.
 */
final class PdoBoundMatchedMutationTransactionAuthorityTest extends TestCase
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

    public function testPublicShapeIsExactlyTheApprovedRootSurface(): void
    {
        $methods = [];
        foreach ((new ReflectionClass(Root::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $methods[] = $method->getName() . ':' . $method->getReturnType();
        }
        sort($methods);
        self::assertSame([
            '__serialize:array',
            '__unserialize:void',
            'failureOf:?Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO',
            'run:mixed',
            'settlement:?Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO',
            'transactionOutcome:?Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum',
        ], $methods);
        self::assertTrue((new ReflectionClass(Root::class))->isFinal());
        self::assertTrue((new ReflectionClass(Root::class))->getConstructor()?->isPrivate());
    }

    public function testCloneSerializeAndRestoreAreRefused(): void
    {
        $root = Owner::strictIdentity(self::pdo())->newTransaction();
        $refusals = [];
        foreach ([
            static fn() => clone($root),
            static fn() => serialize($root),
            static fn() => unserialize('O:' . strlen(Root::class) . ':"' . Root::class . '":0:{}'),
        ] as $attempt) {
            try {
                $attempt();
            } catch (Throwable $refusal) {
                $refusals[] = $refusal::class;
            }
        }
        self::assertSame([Error::class, TransactionLifecycleException::class, TransactionLifecycleException::class], $refusals);
    }

    public function testAnUnissuedRootIsRefusedInMemoryBeforeAnyEffect(): void
    {
        $root = (new ReflectionClass(Root::class))->newInstanceWithoutConstructor();
        $called = false;
        try {
            $root->run(static function () use (&$called): void {
                $called = true;
            });
            self::fail('An unissued root is refused.');
        } catch (TransactionLifecycleException) {
            self::assertFalse($called);
        }
        self::assertNull($root->settlement());
        self::assertNull($root->transactionOutcome());
        self::assertNull($root->failureOf(new TransactionLifecycleException('x')));
    }

    public function testAnEngineErrorBeforeAdmissionEscapesUnchangedAndStopsTheRootsConnection(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        $called = false;
        try {
            $root->run(static function () use (&$called): void {
                $called = true;
            });
            self::fail('The uninitialized driver raises an engine Error.');
        } catch (Throwable $first) {
            self::assertInstanceOf(Error::class, $first, 'A genuine engine Error is never wrapped.');
        }
        self::assertFalse($called, 'The callback never ran: admission failed first.');
        $receipt = $root->settlement();
        self::assertNotNull($receipt);
        self::assertSame($receipt, $root->failureOf($first));
        self::assertNull($receipt->failureSqlState);
        self::assertNull($receipt->failureDriverCode, 'No driver code is invented for an engine Error.');
        self::assertTrue($owner->isStopped(), 'An unproven admission probe retires the connection.');
        try {
            $owner->newTransaction()->run(static fn(): null => null);
            self::fail('A retired connection takes no new root.');
        } catch (InvalidTransactionConfigurationException $refused) {
            self::assertSame(InvalidTransactionConfigurationException::class, $refused::class);
        }
    }

    public function testChildLeaseIsSequentialSubordinateAndNeverSettlesTheRoot(): void
    {
        $pdo = self::pdo();
        $registration = self::registered($pdo);
        $root = Claim::acquireLease($pdo, $registration);

        self::assertFalse(Claim::isRootCallbackActive($pdo, $registration));
        try {
            Claim::acquireChildLease($pdo, $registration);
            self::fail('A child needs the root callback phase.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertTrue(Claim::isRootGateOpen($pdo, $root), 'A refusal touches nothing of the root.');
        }
        self::assertTrue(Claim::enterRootCallback($pdo, $root));
        self::assertFalse(Claim::enterRootCallback($pdo, $root), 'The phase opens once.');
        self::assertFalse(Claim::isRootGateOpen($pdo, $root), 'The root sends nothing while its callback runs.');

        $child = Claim::acquireChildLease($pdo, $registration);
        self::assertTrue(Claim::isChildLeaseCurrent($pdo, $child));
        try {
            Claim::acquireChildLease($pdo, $registration);
            self::fail('No overlapping child.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertTrue(Claim::isChildLeaseCurrent($pdo, $child));
        }
        self::assertFalse(Claim::isLeaseCurrent($pdo, $child), 'A child token is no root lease.');
        self::assertFalse(Claim::releaseChildLease($pdo, $root), 'A root token cannot settle a child.');
        self::assertTrue(Claim::releaseChildLease($pdo, $child));
        self::assertFalse(Claim::isChildLeaseCurrent($pdo, $child));
        self::assertTrue(Claim::isLeaseCurrent($pdo, $root), 'Handing a child back never releases the root.');

        $second = Claim::acquireChildLease($pdo, $registration);
        self::assertTrue(Claim::retireChildLease($pdo, $second));
        self::assertFalse(Claim::isLeaseCurrent($pdo, $root), 'An uncertain child retires the connection for the root too.');
        self::assertTrue(Claim::releaseLease($pdo, $root) === false, 'A retired connection is never released.');
        self::assertTrue(Claim::retireLease($pdo, $root));
    }

    public function testLegacyClaimsAndForeignOwnersCannotTouchARootLease(): void
    {
        $pdo = self::pdo();
        $registration = self::registered($pdo);
        $root = Claim::acquireLease($pdo, $registration);
        Claim::enterRootCallback($pdo, $root);

        self::assertTrue(Claim::exists($pdo), 'A root lease is a claim for the legacy trio.');
        Claim::release($pdo);
        self::assertTrue(Claim::exists($pdo), 'A legacy release never drops a lease.');
        $foreign = new MatchedMutationOwnerRegistration($pdo, false);
        self::assertFalse(Claim::isRootCallbackActive($pdo, $foreign), 'Only the live owner of the root can join it.');
        try {
            Claim::acquireChildLease($pdo, $foreign);
            self::fail('A foreign registration cannot take a child.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertTrue(Claim::isLeaseCurrent($pdo, $root));
        }
        Claim::leaveRootCallback($pdo, $root);
        self::assertTrue(Claim::releaseLease($pdo, $root));
        self::assertFalse(Claim::exists($pdo));
    }

    public function testTheStopCauseIsWeakAndKeepsTheFirstLiveOne(): void
    {
        $pdo = self::pdo();
        $registration = self::registered($pdo);
        $root = Claim::acquireLease($pdo, $registration);
        $first = new TransactionExecutionException('first');
        Claim::noteStopCause($pdo, $first);
        Claim::noteStopCause($pdo, new TransactionExecutionException('later'));
        self::assertSame($first, Claim::stopCause($pdo));
        unset($first);
        gc_collect_cycles();
        self::assertNull(Claim::stopCause($pdo), 'The registry never keeps a Throwable alive.');
        Claim::retireLease($pdo, $root);
    }

    public function testAClosedGateRefusesEveryHolderCallBeforeTheDriverAndNeverMarksDispatch(): void
    {
        $open = false;
        $marked = false;
        $holder = new TransactionAttemptConnection(self::pdo(), static function () use (&$open): bool {
            return $open;
        });
        $holder->beforeNextDispatch(static function () use (&$marked): void {
            $marked = true;
        });
        foreach ([
            static fn() => $holder->attribute(PDO::ATTR_ERRMODE),
            static fn() => $holder->inTransaction(),
            static fn() => $holder->exec('START TRANSACTION READ WRITE'),
            static fn() => $holder->rows('SELECT 1'),
        ] as $call) {
            try {
                $call();
                self::fail('A closed gate refuses the call.');
            } catch (TransactionExecutionException) {
                // A memory-only refusal: the constructor-less driver would have raised an Error instead.
            }
        }
        self::assertFalse($marked, 'A refusal before dispatch is never a sent START.');
        self::assertSame([null, null], $holder->failureFacts());
        $open = true;
        $this->expectException(Error::class);
        $holder->exec('START TRANSACTION READ WRITE');
    }

    public function testTheRegistrationRecordIsReadableThroughReflectionOnlyForTheIssuedPair(): void
    {
        $owner = Owner::strictIdentity(self::pdo());
        $root = $owner->newTransaction();
        self::assertSame($owner, (new ReflectionProperty(Root::class, 'owner'))->getValue($root));
        self::assertNotSame($root, $owner->newTransaction(), 'Every call issues a fresh one-shot root.');
    }

    public function testAStaleMissingOrForeignLeaseGrantsNoHandbackAndNoClearance(): void
    {
        $pdo = self::pdo();
        $registration = self::registered($pdo);
        $stale = Claim::acquireLease($pdo, $registration);
        self::assertTrue(Claim::releaseLease($pdo, $stale));
        self::assertFalse(Claim::releaseLease($pdo, $stale), 'A released token settles nothing twice.');
        self::assertFalse(Claim::retireLease($pdo, $stale), 'A released token cannot retire the connection either.');
        self::assertFalse(Claim::isLeaseCurrent($pdo, $stale));
        self::assertFalse(Claim::isRootGateOpen($pdo, $stale), 'A stale token never opens the gate.');
        self::assertFalse(Claim::enterRootCallback($pdo, $stale), 'A stale token never opens a callback phase.');

        $current = Claim::acquireLease($pdo, $registration);
        self::assertFalse(Claim::releaseLease($pdo, $stale), 'A stale token cannot release the current lease.');
        self::assertFalse(Claim::retireLease($pdo, $stale));
        self::assertTrue(Claim::isLeaseCurrent($pdo, $current), 'The current lease is untouched by a stale token.');
        self::assertFalse(Claim::isStopped($pdo), 'No stale call recorded a stop.');

        $other = self::pdo();
        self::assertFalse(Claim::isLeaseCurrent($other, $current), 'A lease of another connection grants nothing here.');
        self::assertFalse(Claim::releaseLease($other, $current), 'No registry entry: nothing to hand back.');
        self::assertFalse(Claim::isRootGateOpen($other, $current));
        self::assertFalse(Claim::isStopped($other), 'A missing entry is not a stop; it also grants no clearance.');
        self::assertTrue(Claim::releaseLease($pdo, $current));
    }

    public function testAStaleChildTokenCannotSettleALaterChildNorTheRoot(): void
    {
        $pdo = self::pdo();
        $registration = self::registered($pdo);
        $root = Claim::acquireLease($pdo, $registration);
        Claim::enterRootCallback($pdo, $root);
        $first = Claim::acquireChildLease($pdo, $registration);
        self::assertTrue(Claim::releaseChildLease($pdo, $first));

        $second = Claim::acquireChildLease($pdo, $registration);
        self::assertFalse(Claim::releaseChildLease($pdo, $first), 'A stale child token releases nothing.');
        self::assertFalse(Claim::retireChildLease($pdo, $first), 'A stale child token retires nothing.');
        self::assertTrue(Claim::isChildLeaseCurrent($pdo, $second));
        self::assertTrue(Claim::isLeaseCurrent($pdo, $root));
        self::assertFalse(Claim::isStopped($pdo));
        self::assertTrue(Claim::releaseChildLease($pdo, $second));
        self::assertTrue(Claim::releaseLease($pdo, $root), 'The root is released only by its own token, after its child handed back.');
    }
}
