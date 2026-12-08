<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Closure;
use Fiber;
use LogicException;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationDriver;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationExecution;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationFailureRecorder;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationOwnerRegistration;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationResourceProof;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationResourceFrame as Frame;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationTarget;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim as Claim;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionLease;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The owner's resource-frame lifecycle (#132 S1-U4, Lead R1 F143-01..05) through the actual production methods
 * {@see Owner::hostWork()}, {@see Owner::scope()} (subordinate) and {@see Owner::stopAfterCompositeFailure()}, the
 * actual single registry, the actual shared proof and the actual matched engine. SIMULATED evidence: the driver is the
 * scripted PDO with its exact call ledger, so a Fiber suspension, a gate loss or a fault can be placed at an exact
 * driver event. The owner's own entry (a Basic scope's admission) requires the exact native class, so the owning frame
 * is seeded through the registry exactly as that admission leaves it; the native Basic and root paths are in the
 * Integration suite.
 */
final class PdoMatchedMutationCompositeLifecycleTest extends TestCase
{
    private static function pdo(bool $active = false): MatchedMutationScriptedPdo
    {
        $pdo = new MatchedMutationScriptedPdo($active);
        $pdo->errorMode = PDO::ERRMODE_EXCEPTION;

        return $pdo;
    }

    private static function registration(Owner $owner): MatchedMutationOwnerRegistration
    {
        $read = Closure::bind(static fn(Owner $bound): ?MatchedMutationOwnerRegistration => $bound->registration, null, Owner::class);
        $registration = $read($owner);
        self::assertNotNull($registration);

        return $registration;
    }

    /**
     * The session snapshot the scripted connection reports, then an empty ledger.
     *
     * @return array{id: string, autocommit: int, version: string, sqlMode: string, foreignKeys: int, uniqueChecks: int, isolation: string, readOnly: int}
     */
    private static function snapshot(MatchedMutationScriptedPdo $pdo): array
    {
        [$session] = (new MatchedMutationDriver($pdo))->inspect(Stage::Probe);
        $pdo->calls = $pdo->trace = $pdo->controls = $pdo->controlSql = [];

        return $session;
    }

    /**
     * The exact driver ledger of one boundary proof on a fresh scripted connection in the same state.
     *
     * @return list<string>
     */
    private static function proofLedger(bool $active): array
    {
        $reference = self::pdo($active);
        $driver = new MatchedMutationDriver($reference);
        $driver->activityHint();
        $driver->inspect(Stage::Probe);

        return $reference->calls;
    }

    /**
     * A Basic scope frame of this owner, exactly as its proven admission leaves it: current, in its work phase.
     *
     * @return array{Owner, MatchedMutationOwnerRegistration, Frame}
     */
    private static function basic(MatchedMutationScriptedPdo $pdo): array
    {
        $owner = Owner::strictIdentity($pdo);
        $registration = self::registration($owner);
        $frame = new Frame(false, false, Claim::acquireLease($pdo, $registration));
        self::assertTrue(Claim::openFrame($pdo, $frame, true));
        $frame->session = self::snapshot($pdo);
        self::assertTrue(Claim::beginWork($pdo, $frame));

        return [$owner, $registration, $frame];
    }

    /**
     * A root frame of this owner inside its callback with its transaction active, exactly as the root leaves it.
     *
     * @return array{Owner, MatchedMutationOwnerRegistration, Frame, TransactionConnectionLease}
     */
    private static function root(MatchedMutationScriptedPdo $pdo): array
    {
        $owner = Owner::strictIdentity($pdo);
        $registration = self::registration($owner);
        $lease = Claim::acquireLease($pdo, $registration);
        $frame = new Frame(true, false, $lease);
        $frame->session = self::snapshot($pdo);
        self::assertTrue(Claim::enterRootCallback($pdo, $lease, $frame));

        return [$owner, $registration, $frame, $lease];
    }

    /** @param callable(): mixed $call */
    private static function thrown(callable $call): ?Throwable
    {
        try {
            $call();
        } catch (Throwable $caught) {
            return $caught;
        }

        return null;
    }

    /** @param callable(): mixed $call */
    private static function thrownClass(callable $call): string
    {
        $thrown = self::thrown($call);

        return $thrown === null ? 'none' : $thrown::class;
    }

    private static function plan(): SafeMatchedIdentityMutationPlan
    {
        return new SafeMatchedIdentityMutationPlan('fixture', 'ledger', ['id' => Domain::integer(0, 999)], ['v']);
    }

    public function testAReturnedHostWorkMovesStraightIntoItsProofAndNothingElseCanStartUntilItEnds(): void
    {
        $pdo = self::pdo();
        [$owner, $registration, $frame] = self::basic($pdo);
        $refusals = new CompositeCallCounter();
        $nested = new CompositeCallCounter();
        $pdo->onEvent = static function (string $event) use ($owner, $pdo, $registration, $refusals, $nested): void {
            if (! str_starts_with($event, 'query:probe:') || $refusals->calls++ > 0) {
                return;
            }
            // Reentry from inside the boundary proof's own driver call: every participating access is refused in memory.
            foreach ([
                'hostWork' => static fn() => $owner->hostWork(static function () use ($nested): void {
                    ++$nested->calls;
                }),
                'stop' => static fn() => $owner->stopAfterCompositeFailure(new LogicException('x'), static function () use ($nested): void {
                    ++$nested->calls;
                }),
                'scope' => static fn() => $owner->scope(static function () use ($nested): void {
                    ++$nested->calls;
                }),
                'operation' => static fn() => $owner->newAttempt()->runByIdentity($pdo, self::plan(), 1, ['v' => 1]),
                'child' => static fn() => Claim::acquireChildLease($pdo, $registration),
            ] as $name => $call) {
                $refusals->events[] = $name . ':' . (self::thrownClass($call));
            }
        };

        $result = $owner->hostWork(static fn(PDO $raw): string => $raw === $pdo ? 'same' : 'other');

        self::assertSame('same', $result, 'The callback received the exact registered PDO and its result is returned unchanged.');
        self::assertSame([
            'hostWork:' . TransactionLifecycleException::class,
            'stop:' . TransactionLifecycleException::class,
            'scope:' . TransactionLifecycleException::class,
            'operation:' . InvalidTransactionConfigurationException::class,
            'child:' . InvalidTransactionConfigurationException::class,
        ], $refusals->events);
        self::assertSame(0, $nested->calls, 'No nested callback ran during the proof.');
        self::assertSame(self::proofLedger(false), $pdo->calls, 'Exactly one boundary proof reached the driver.');
        self::assertSame([], $pdo->controls, 'A resource scope sends no transaction control.');
        self::assertTrue(Claim::isFrameGateOpen($pdo, $frame), 'The proven boundary leaves the frame current and idle.');
        self::assertFalse($owner->isStopped());
    }

    public function testAGateLostDuringTheFinalProofReadNeverReturnsTheHostWorkResult(): void
    {
        $pdo = self::pdo();
        [$owner, , $frame] = self::basic($pdo);
        $ledger = self::proofLedger(false);
        $seen = new CompositeCallCounter();
        $pdo->onEvent = static function () use ($pdo, $ledger, $seen): void {
            if (++$seen->calls === count($ledger)) {
                Claim::stopAuthority($pdo); // The authority is lost while the last proof read is in flight.
            }
        };

        $failure = self::thrown(static fn() => $owner->hostWork(static fn(): string => 'payload'));

        // Whether the driver's own gate after the last call or the proof's final gate check catches it first, the loss
        // leaves as the owner proof's TransactionExecutionException and never as the callback's result.
        self::assertInstanceOf(TransactionExecutionException::class, $failure);
        self::assertSame($ledger, $pdo->calls, 'No call followed the last proof read.');
        self::assertTrue($owner->isStopped());
    }

    public function testTheContinuityProofChecksItsGateAgainAfterTheLastDriverResult(): void
    {
        $pdo = self::pdo();
        $expected = self::snapshot($pdo);
        $answers = new CompositeCallCounter();
        // The first answer admits the proof; the authority is gone once the final driver result is in.
        $gate = static function () use ($answers): bool {
            return ++$answers->calls === 1;
        };

        $failure = self::thrown(static fn() => MatchedMutationResourceProof::requireContinuity(new MatchedMutationDriver($pdo), $gate, $expected, false, false));

        self::assertInstanceOf(TransactionExecutionException::class, $failure);
        self::assertSame('The resource scope authority was lost during its boundary proof.', $failure->getMessage());
        self::assertSame(2, $answers->calls);
        self::assertSame(self::proofLedger(false), $pdo->calls, 'The proof read itself completed; only its result was refused.');
    }

    public function testALibraryDetectedProofFailureLeavesAsTheExecutionExceptionAndAnExternalOneUnchanged(): void
    {
        $pdo = self::pdo();
        [$owner, , $frame] = self::basic($pdo);
        $pdo->faults['query:probe'] = false; // The driver reports failure by return value.
        $detected = self::thrown(static fn() => $owner->hostWork(static fn(): int => 1));
        self::assertInstanceOf(TransactionExecutionException::class, $detected);
        self::assertSame('The Host work boundary proof could not be confirmed.', $detected->getMessage());
        self::assertInstanceOf(MatchedMutationExecutionException::class, $detected->getPrevious(), 'The library-detected failure is its previous.');
        self::assertTrue($owner->isStopped());

        $pdo = self::pdo();
        [$owner, , $frame] = self::basic($pdo);
        $external = new PDOException('server gone');
        $pdo->faults['query:probe'] = $external;
        self::assertSame($external, self::thrown(static fn() => $owner->hostWork(static fn(): int => 1)), 'A genuine external Throwable escapes unchanged.');
        self::assertTrue($owner->isStopped());
    }

    public function testAFiberDestroyedDuringTheHostWorkProofStopsTheResourceWithNoFurtherCall(): void
    {
        $pdo = self::pdo();
        [$owner, , $frame] = self::basic($pdo);
        $pdo->onEvent = static function (string $event): void {
            if (str_starts_with($event, 'query:probe:')) {
                Fiber::suspend('inside the proof');
            }
        };
        $fiber = new Fiber(static fn() => $owner->hostWork(static fn(): string => 'payload'));
        self::assertSame('inside the proof', $fiber->start());
        $seen = $pdo->calls;
        self::assertFalse($owner->isStopped(), 'Still running: nothing decided yet.');
        unset($fiber);
        gc_collect_cycles();

        self::assertTrue($owner->isStopped(), 'An interrupted proof stops the resource.');
        self::assertSame($seen, $pdo->calls, 'No probe, release or other call after the interruption.');
        self::assertFalse(Claim::isFrameGateOpen($pdo, $frame));
    }

    public function testASubordinateScopeKeepsItsOwnFrameUntilItsHandbackAndRestoresTheRootOnlyAfter(): void
    {
        $pdo = self::pdo(true);
        [$owner, $registration, $root, $lease] = self::root($pdo);
        $during = new CompositeCallCounter();
        $pdo->onEvent = static function (string $event) use ($owner, $pdo, $registration, $root, $during): void {
            if (! str_starts_with($event, 'query:probe:') || $during->calls++ > 0) {
                return;
            }
            $during->events[] = Claim::currentFrame($pdo, $registration) === $root ? 'root-restored' : 'scope-current';
            $during->events[] = self::thrownClass(static fn() => Claim::acquireChildLease($pdo, $registration));
            $during->events[] = self::thrownClass(static fn() => $owner->hostWork(static fn() => null));
        };

        $payload = $owner->scope(static fn(Owner $scope): string => 'payload');

        self::assertSame('payload', $payload);
        self::assertSame(['scope-current', InvalidTransactionConfigurationException::class, TransactionLifecycleException::class], $during->events);
        self::assertSame(self::proofLedger(true), $pdo->calls, 'Exactly one handback proof, expected active.');
        self::assertSame([], $pdo->controls, 'The scope sends no transaction control and never ends the root.');
        self::assertSame($root, Claim::currentFrame($pdo, $registration), 'The root frame is current again after the handback.');
        self::assertTrue(Claim::isFrameGateOpen($pdo, $root));
        Claim::leaveRootCallback($pdo, $lease);
        self::assertTrue(Claim::isRootGateOpen($pdo, $lease), 'The root lease was never touched by the scope.');
        self::assertTrue(Claim::releaseLease($pdo, $lease));
    }

    /** @return iterable<string, array{string}> */
    public static function unfinished(): iterable
    {
        yield 'hostWork suspended' => ['hostWork'];
        yield 'cleanup suspended' => ['cleanup'];
        yield 'operation pending' => ['child'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unfinished')]
    public function testAScopeThatReturnsWhileItsWorkIsUnfinishedIsFencedWithoutAProofOrPayload(string $pending): void
    {
        $pdo = self::pdo(true);
        [$owner, $registration, $root, $lease] = self::root($pdo);
        $holder = new CompositeFiberHolder();
        $first = new LogicException('first');
        $cleanups = new CompositeCallCounter();

        $escaped = self::thrown(static fn() => $owner->scope(static function (Owner $scope) use ($pdo, $registration, $pending, $holder, $first, $cleanups): string {
            if ($pending === 'child') {
                $holder->lease = Claim::acquireChildLease($pdo, $registration); // An operation that never handed back.

                return 'payload';
            }
            if ($pending === 'cleanup') {
                $operation = Claim::acquireChildLease($pdo, $registration);
                Claim::releaseChildLease($pdo, $operation);
                Claim::offerCandidate($pdo, $operation, $first);
            }
            $holder->fiber = new Fiber(static function () use ($scope, $pending, $first, $cleanups): void {
                if ($pending === 'hostWork') {
                    $scope->hostWork(static function (): void {
                        Fiber::suspend('hostWork pending');
                    });

                    return;
                }
                $scope->stopAfterCompositeFailure($first, static function () use ($cleanups): void {
                    ++$cleanups->calls;
                    Fiber::suspend('cleanup pending');
                });
            });
            $holder->fiber->start();

            return 'payload';
        }));

        self::assertNotNull($escaped, 'No payload returns while work is unfinished.');
        if ($pending === 'cleanup') {
            self::assertSame($first, $escaped, 'The primary recorded before the cleanup ran is the exact escaping cause.');
            self::assertSame(1, $cleanups->calls);
        } else {
            self::assertInstanceOf(TransactionExecutionException::class, $escaped);
        }
        self::assertSame([], $pdo->calls, 'No handback proof or any other driver call was made.');
        self::assertTrue($owner->isStopped());
        self::assertTrue(Claim::isPhaseBusy($pdo), 'The unfinished phase was not erased as if it had completed.');
        self::assertSame($root, Claim::currentFrame($pdo, $registration));
        self::assertFalse(Claim::isFrameGateOpen($pdo, $root), 'The root frame cannot resume work.');
        Claim::leaveRootCallback($pdo, $lease);
        self::assertFalse(Claim::isRootGateOpen($pdo, $lease), 'The root sends nothing more.');

        if ($holder->fiber !== null) {
            $fiber = $holder->fiber;
            $late = self::thrown(static function () use ($fiber): void {
                $fiber->resume();
            });
            self::assertTrue($pending === 'cleanup' ? $late === null : $late instanceof Throwable, 'A late continuation is refused, never restored.');
            self::assertSame([], $pdo->calls, 'The late continuation reached no driver call.');
            self::assertFalse(Claim::isRootGateOpen($pdo, $lease));
        }
    }

    public function testAFreshRefusedInvocationInvalidatesAnEarlierCandidateButIssuanceAndARefusedRepeatDoNot(): void
    {
        foreach (['control', 'fresh refusal', 'issuance only', 'repeat of a consumed attempt', 'another owner'] as $case) {
            $pdo = self::pdo();
            [$owner, $registration, $frame] = self::basic($pdo);
            $consumed = $owner->newAttempt();
            self::assertNotNull(self::thrown(static fn() => $consumed->runByIdentity($pdo, self::plan(), 1, ['v' => 1], Ownership::JoinHost)));
            $first = new LogicException('first');
            $operation = Claim::acquireChildLease($pdo, $registration);
            Claim::releaseChildLease($pdo, $operation);
            Claim::offerCandidate($pdo, $operation, $first);
            self::assertSame($first, $frame->candidate, $case);

            if ($case === 'fresh refusal') {
                $refusal = self::thrown(static fn() => $owner->newAttempt()->runByIdentity($pdo, self::plan(), 1, ['v' => 1], Ownership::JoinHost));
                self::assertInstanceOf(InvalidTransactionConfigurationException::class, $refusal, 'An explicit JoinHost inside a Basic scope is refused in memory.');
            } elseif ($case === 'issuance only') {
                $owner->newAttempt();
            } elseif ($case === 'repeat of a consumed attempt') {
                self::assertInstanceOf(TransactionLifecycleException::class, self::thrown(static fn() => $consumed->runByIdentity($pdo, self::plan(), 1, ['v' => 1])));
            } elseif ($case === 'another owner') {
                $foreign = self::pdo();
                self::assertNotNull(self::thrown(static fn() => Owner::strictIdentity($foreign)->newAttempt()->runByIdentity($foreign, self::plan(), 1, ['v' => 1], Ownership::JoinHost)));
            }

            $cleanups = new CompositeCallCounter();
            $owner->stopAfterCompositeFailure($first, static function () use ($cleanups): void {
                ++$cleanups->calls;
            });
            self::assertSame($case === 'fresh refusal' ? 0 : 1, $cleanups->calls, $case);
            self::assertTrue($owner->isStopped(), $case);
            self::assertSame([], $pdo->calls, "$case: no driver call by the library.");
        }
    }

    public function testALaterReportOrAManufacturedFailureNeverReplacesTheFirstCauseOfARetiredOperation(): void
    {
        $pdo = self::pdo();
        [$owner, $registration, $frame] = self::basic($pdo);
        $childFirst = new LogicException('the retired operation\'s exact first');
        $operation = Claim::acquireChildLease($pdo, $registration);
        self::assertTrue(Claim::retireChildLease($pdo, $operation));
        Claim::noteStopCause($pdo, $childFirst);
        $owner->stopAfterCompositeFailure(new LogicException('a later report'), static function (): void {
            self::fail('A retired resource is never qualified.');
        });
        self::assertSame($childFirst, $frame->stopFirst, 'The earlier recorded cause stays first.');
        self::assertSame($childFirst, Claim::stopCause($pdo));

        $pdo = self::pdo(true);
        [$owner, $registration, $root] = self::root($pdo);
        $childFirst = new LogicException('the retired child\'s exact first');
        $escaped = self::thrown(static fn() => $owner->scope(static function () use ($pdo, $registration, $childFirst): string {
            $operation = Claim::acquireChildLease($pdo, $registration);
            Claim::retireChildLease($pdo, $operation); // The child retired the connection; the callback swallowed its failure.
            Claim::noteStopCause($pdo, $childFirst);

            return 'payload';
        }));
        self::assertSame($childFirst, $escaped, 'The exact recorded first escapes, not a manufactured failure.');
        self::assertSame($childFirst, $root->stopFirst, 'The root names the same first cause.');
        self::assertSame([], $pdo->calls, 'No proof was attempted on a retired resource.');
        unset($childFirst, $escaped);
        gc_collect_cycles();
        $fallback = self::thrown(static fn() => $owner->scope(static fn(): int => 1));
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, $fallback, 'A stopped root takes no new scope.');
    }

    public function testAMatchedOperationUnderAFrameMustObserveTheFramesVerifiedSessionBeforeAnyControl(): void
    {
        $pdo = self::pdo();
        $enclosing = self::snapshot($pdo);
        $enclosing['id'] = '99'; // The frame verified another session than the one the operation now observes.
        $execution = new MatchedMutationExecution($pdo, static fn(): bool => true, new MatchedMutationFailureRecorder(), $enclosing);

        $failure = self::thrown(static fn() => $execution->runTarget(MatchedMutationTarget::identity(self::plan(), self::plan()->normalizeIdentity(1)), ['v' => 1], Ownership::Owned, false));

        self::assertInstanceOf(MatchedMutationExecutionException::class, $failure);
        self::assertSame([], $pdo->controls, 'No transaction control and no recovery SQL.');
        self::assertSame(Disposition::DiscardRequired, $execution->settlement()?->disposition, 'Not a known refusal: the operation is retired.');

        $pdo = self::pdo();
        $pdo->rows = [[1]];
        $same = self::snapshot($pdo);
        $execution = new MatchedMutationExecution($pdo, static fn(): bool => true, new MatchedMutationFailureRecorder(), $same);
        self::assertTrue($execution->runTarget(MatchedMutationTarget::identity(self::plan(), self::plan()->normalizeIdentity(1)), ['v' => 1], Ownership::Owned, false), 'Control: the same session runs normally.');
        self::assertSame(['begin', 'commit'], $pdo->controls);
    }
}
