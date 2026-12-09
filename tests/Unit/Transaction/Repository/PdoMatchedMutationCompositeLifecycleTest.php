<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Closure;
use Fiber;
use LogicException;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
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
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt as Attempt;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim as Claim;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionLease;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;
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
        self::assertTrue(Claim::isPhaseBusy($pdo), 'Control: a proof that never returned stays pending.');
        self::assertInstanceOf(TransactionLifecycleException::class, self::thrown(static fn() => $owner->stopAfterCompositeFailure(new LogicException('x'))), 'Control: a report while that proof is pending is refused.');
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

    /** @return iterable<string, array{bool}> */
    public static function enclosingKinds(): iterable
    {
        yield 'Basic scope, expected idle, observed active' => [false];
        yield 'root or subordinate scope, expected active, observed idle' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('enclosingKinds')]
    public function testTheSameSessionWithContradictedExpectedActivityIsALossOfTheEnclosingResourceNotANoAccessRefusal(bool $joinsHost): void
    {
        // The actual shared engine, with the frame's exact snapshot: only the stable activity contradicts the frame.
        $pdo = self::pdo(! $joinsHost);
        $snapshot = self::snapshot($pdo);
        $recorder = new MatchedMutationFailureRecorder();
        $execution = new MatchedMutationExecution($pdo, static fn(): bool => true, $recorder, $snapshot);

        $failure = self::thrown(static fn() => $execution->runTarget(MatchedMutationTarget::identity(self::plan(), self::plan()->normalizeIdentity(1)), ['v' => 1], $joinsHost ? Ownership::JoinHost : Ownership::Owned, false));

        self::assertInstanceOf(MatchedMutationExecutionException::class, $failure);
        $settlement = $execution->settlement();
        self::assertNotNull($settlement);
        self::assertSame(Disposition::DiscardRequired, $settlement->disposition, 'Never the NoAccess of a known refusal.');
        self::assertSame($joinsHost ? Transaction::HostLost : Transaction::Unknown, $settlement->transactionOutcome);
        self::assertNull($settlement->sqlState, 'No invented driver evidence.');
        $evidence = $recorder->evidenceFor($failure, $settlement);
        self::assertSame([Source::LibraryDetected, Site::AdmissionEligibility], [$evidence->source, $evidence->site]);
        self::assertSame([], $pdo->controls, 'No transaction control and no recovery SQL.');

        // Control: the same observation without an enclosing frame stays the ordinary standalone known refusal.
        $pdo = self::pdo(! $joinsHost);
        $standalone = new MatchedMutationExecution($pdo, static fn(): bool => true, new MatchedMutationFailureRecorder());
        $refusal = self::thrown(static fn() => $standalone->runTarget(MatchedMutationTarget::identity(self::plan(), self::plan()->normalizeIdentity(1)), ['v' => 1], $joinsHost ? Ownership::JoinHost : Ownership::Owned, false));
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, $refusal);
        self::assertSame(Disposition::NoAccess, $standalone->settlement()?->disposition);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('enclosingKinds')]
    public function testAnOperationWhoseEligibilityFailsUnderAQualifiedFrameStopsItAndTheNextHostWorkIsRefused(bool $joinsHost): void
    {
        // The scripted class fails the actual eligibility predicate; under a frame that already qualified the connection
        // that is a contradiction of the frame, not a standalone NoAccess refusal.
        $pdo = self::pdo($joinsHost);
        [$owner, , $frame] = $joinsHost ? self::root($pdo) : self::basic($pdo); // The frame is held, as its call frame does.
        $attempt = $owner->newAttempt();
        $failure = self::thrown(static fn() => $attempt->runByIdentity($pdo, self::plan(), 1, ['v' => 1]));

        self::assertInstanceOf(TransactionExecutionException::class, $failure);
        self::assertSame(Disposition::DiscardRequired, $attempt->settlement()?->disposition);
        $evidence = $owner->failureOf($attempt, $failure);
        self::assertNotNull($evidence, 'The exact first is the attempt\'s own first.');
        self::assertSame($attempt->settlement(), $evidence->settlement);
        self::assertSame([Source::LibraryDetected, Site::AdmissionEligibility], [$evidence->source, $evidence->site]);
        self::assertTrue(Claim::isRetired($pdo));
        $callbacks = new CompositeCallCounter();
        $refused = self::thrown(static fn() => $owner->hostWork(static function () use ($callbacks): void {
            ++$callbacks->calls;
        }));
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, $refused);
        $owner->stopAfterCompositeFailure($failure, static function () use ($callbacks): void {
            ++$callbacks->calls;
        });
        self::assertSame(0, $callbacks->calls, 'No trusted callback and no cleanup for a contradicted resource.');
        self::assertSame([], $pdo->calls, 'No outer driver call.');
        self::assertSame([], $pdo->controls);
        self::assertFalse(Claim::isFrameGateOpen($pdo, $frame), 'The contradicted frame is fenced.');

        // Control: outside every frame the same predicate is the ordinary known refusal, and nothing is stopped.
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::thrown(static fn() => $attempt->runByIdentity($pdo, self::plan(), 1, ['v' => 1])));
        self::assertSame(Disposition::NoAccess, $attempt->settlement()?->disposition);
        self::assertFalse($owner->isStopped());
    }

    /**
     * The attempt's own private terminal handoff, the exact code path every bound operation ends with.
     */
    private static function handOff(Attempt $attempt, MatchedMutationOwnerRegistration $registration, PDO $pdo, TransactionConnectionLease $lease, MatchedMutationSettlementDTO $settlement, ?Throwable $first): void
    {
        $call = Closure::bind(static function (Attempt $bound) use ($registration, $pdo, $lease, $settlement, $first): void {
            $bound->handOff($registration, $pdo, $lease, false, $settlement, $first, null, true, false);
        }, null, Attempt::class);
        $call($attempt);
    }

    public function testAFreshInvocationWhileAnEarlierOperationIsPendingKeepsThatOperationFromReopeningEligibility(): void
    {
        foreach (['control', 'fresh refusal while pending'] as $case) {
            $pdo = self::pdo();
            [$owner, $registration, $frame] = self::basic($pdo);
            // SEEDED: the earlier operation's lease is taken through the registry exactly as its attempt takes it.
            $earlier = $owner->newAttempt();
            $lease = Claim::acquireChildLease($pdo, $registration);
            if ($case !== 'control') {
                $refusal = self::thrown(static fn() => $owner->newAttempt()->runByIdentity($pdo, self::plan(), 1, ['v' => 1]));
                self::assertInstanceOf(InvalidTransactionConfigurationException::class, $refusal, 'Refused in memory while the earlier operation is pending.');
                self::assertTrue(Claim::isChildLeaseCurrent($pdo, $lease), 'The earlier operation keeps its own lease and gate.');
            }
            $first = new LogicException('the earlier operation\'s exact first');
            $idle = new MatchedMutationSettlementDTO(Effect::NoMatch, Transaction::RolledBack, Disposition::IdleConfirmed, null, null, null);

            self::handOff($earlier, $registration, $pdo, $lease, $idle, $first);

            self::assertSame(Disposition::IdleConfirmed, $earlier->settlement()?->disposition, "$case: its normal result is unchanged.");
            self::assertFalse($owner->isStopped(), "$case: an authentic handback.");
            self::assertTrue(Claim::isFrameGateOpen($pdo, $frame), "$case: the lease was handed back.");
            self::assertSame($case === 'control' ? $first : null, $frame->candidate, $case);
            $cleanups = new CompositeCallCounter();
            $owner->stopAfterCompositeFailure($first, static function () use ($cleanups): void {
                ++$cleanups->calls;
            });
            self::assertSame($case === 'control' ? 1 : 0, $cleanups->calls, $case);
            self::assertSame([], $pdo->calls, "$case: no driver call by the library.");
        }
    }

    /** The consumer-shaped trusted lock statement on the exact raw PDO: affirmative with its cursor closed, or a throw. */
    private static function lockCall(PDO $raw, string $sql): void
    {
        $statement = $raw->query($sql);
        if (! $statement instanceof PDOStatement) {
            throw new RuntimeException('The lock call was not acknowledged.');
        }
        $row = $statement->fetch(PDO::FETCH_NUM);
        if ($statement->closeCursor() !== true || ! is_array($row) || ! in_array($row[0] ?? null, [1, '1'], true)) {
            throw new RuntimeException('The lock call was not affirmative.');
        }
    }

    private static function idle(): MatchedMutationSettlementDTO
    {
        return new MatchedMutationSettlementDTO(Effect::NoMatch, Transaction::RolledBack, Disposition::IdleConfirmed, null, null, null);
    }

    /** @return iterable<string, array{string, array<string, Throwable|false>, array<string, list<int|string|null>>}> */
    public static function lockFailures(): iterable
    {
        yield 'acquisition cursor close failed' => ['acquire', ['close:lock:1' => false], []];
        yield 'acquisition not affirmative' => ['acquire', [], ['lock:1' => [0]]];
        yield 'acquisition not acknowledged' => ['acquire', ['query:lock:1' => false], []];
        yield 'release not affirmative' => ['release', [], ['lock:2' => [0]]];
        yield 'release threw' => ['release', ['query:lock:2' => new PDOException('server gone')], []];
        yield 'release freed the lock but its cursor close failed' => ['release', ['close:lock:2' => false], []];
    }

    /**
     * SIMULATED through the actual owner hostWork with a scripted emitting statement: a trusted acquisition or release
     * that fails (a false or non-affirmative result, a throw, a failed cursor close) escapes as its exact Throwable, an
     * earlier operation's receipt stays as it was, and nothing participates afterwards: no probe, no cleanup.
     */
    /**
     * @param array<string, Throwable|false> $faults
     * @param array<string, list<int|string|null>> $values
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('lockFailures')]
    public function testAFailedTrustedLockCallInsideHostWorkEscapesExactlyAndNothingParticipatesAfterwards(string $at, array $faults, array $values): void
    {
        $pdo = self::pdo();
        $pdo->faults = $faults;
        $pdo->sessionValues = $values;
        [$owner, $registration, $frame] = self::basic($pdo);
        $earlier = null;
        $failure = self::thrown(static function () use ($owner, $pdo, $registration, &$earlier): void {
            $owner->hostWork(static fn(PDO $raw) => self::lockCall($raw, "SELECT GET_LOCK('l', 0)"));
            // SEEDED earlier operation, ended through its actual terminal handoff with a confirmed idle end.
            $earlier = $owner->newAttempt();
            self::handOff($earlier, $registration, $pdo, Claim::acquireChildLease($pdo, $registration), self::idle(), null);
            $owner->hostWork(static fn(PDO $raw) => self::lockCall($raw, "SELECT RELEASE_LOCK('l')"));
        });

        self::assertNotNull($failure);
        self::assertTrue(str_ends_with($pdo->calls[count($pdo->calls) - 1], ':lock'), 'The failing trusted statement was the last driver call: no probe followed.');
        $seen = $pdo->calls;
        self::assertTrue($owner->isStopped());
        self::assertSame($failure, $frame->stopFirst, 'The exact Throwable of the callback is the first cause.');
        if ($at === 'release') {
            self::assertInstanceOf(Attempt::class, $earlier);
            self::assertSame(Disposition::IdleConfirmed, $earlier->settlement()?->disposition, 'The earlier receipt is unchanged.');
        }
        $cleanups = new CompositeCallCounter();
        $owner->stopAfterCompositeFailure($failure, static function () use ($cleanups): void {
            ++$cleanups->calls;
        });
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::thrown(static fn() => $owner->hostWork(static function () use ($cleanups): void {
            ++$cleanups->calls;
        })));
        self::assertSame(0, $cleanups->calls, 'A hostWork failure is never qualified.');
        self::assertSame($seen, $pdo->calls, 'Nothing participated afterwards.');
        self::assertSame([], $pdo->controls);
    }

    /** @return iterable<string, array{array<string, Throwable|false>, array<string, list<int|string|null>>}> */
    public static function releaseFailures(): iterable
    {
        yield 'release not affirmative' => [[], ['lock:1' => [0]]];
        yield 'release threw' => [['query:lock:1' => new PDOException('server gone')], []];
        yield 'release freed the lock but its cursor close failed' => [['close:lock:1' => false], []];
    }

    /**
     * SIMULATED: a qualified cleanup whose trusted release fails is called exactly once; its Throwable stays secondary,
     * the exact first and the operation's receipt are preserved, and nothing follows the release statement.
     */
    /**
     * @param array<string, Throwable|false> $faults
     * @param array<string, list<int|string|null>> $values
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('releaseFailures')]
    public function testAFailedReleaseInsideAQualifiedCleanupStaysSecondaryAndKeepsTheExactFirstAndReceipt(array $faults, array $values): void
    {
        $pdo = self::pdo();
        $pdo->faults = $faults;
        $pdo->sessionValues = $values;
        [$owner, $registration, $frame] = self::basic($pdo);
        $first = new DuplicateFirst('the operation\'s exact first');
        $operation = $owner->newAttempt();
        self::handOff($operation, $registration, $pdo, Claim::acquireChildLease($pdo, $registration), self::idle(), $first);
        $receipt = $operation->settlement();
        $cleanups = new CompositeCallCounter();

        $owner->stopAfterCompositeFailure($first, static function () use ($pdo, $cleanups): void {
            ++$cleanups->calls;
            self::lockCall($pdo, "SELECT RELEASE_LOCK('l')");
        });

        self::assertSame(1, $cleanups->calls);
        self::assertNotNull($frame->secondary, 'The release failure is kept as secondary only.');
        self::assertNotSame($first, $frame->secondary);
        self::assertSame($first, $frame->stopFirst, 'The exact first stays the primary.');
        self::assertSame($receipt, $operation->settlement());
        self::assertSame($receipt, $owner->failureOf($operation, $first)?->settlement);
        self::assertTrue($owner->isStopped());
        self::assertTrue(str_ends_with($pdo->calls[count($pdo->calls) - 1], ':lock'), 'Nothing followed the release statement.');
        self::assertSame([], $pdo->controls);
    }

    public function testADiscardRequiredOperationAnEarlierFrameAndAnEnclosingFramesCandidateGetZeroCleanup(): void
    {
        // DiscardRequired: the operation's actual handoff retires; there is no candidate.
        $pdo = self::pdo();
        [$owner, $registration, $frame] = self::basic($pdo);
        $first = new LogicException('first');
        $discarded = new MatchedMutationSettlementDTO(Effect::NotRun, Transaction::Unknown, Disposition::DiscardRequired, Stage::Update, null, null);
        self::handOff($owner->newAttempt(), $registration, $pdo, Claim::acquireChildLease($pdo, $registration), $discarded, $first);
        $cleanups = new CompositeCallCounter();
        $owner->stopAfterCompositeFailure($first, static function () use ($cleanups): void {
            ++$cleanups->calls;
        });
        self::assertSame(0, $cleanups->calls, 'DiscardRequired');
        self::assertNull($frame->candidate);

        // Next scope: a candidate of an earlier Basic frame that was handed back is never this frame's.
        $pdo = self::pdo();
        [$owner, $registration, $earlier] = self::basic($pdo);
        self::handOff($owner->newAttempt(), $registration, $pdo, Claim::acquireChildLease($pdo, $registration), self::idle(), $first);
        self::assertSame($first, $earlier->candidate, 'Control: the earlier frame had it.');
        self::assertTrue(Claim::enterProof($pdo, $earlier));
        self::assertTrue(Claim::handBackFrame($pdo, $earlier));
        $next = new Frame(false, false, Claim::acquireLease($pdo, $registration));
        self::assertTrue(Claim::openFrame($pdo, $next, true));
        $next->session = $earlier->session;
        self::assertTrue(Claim::beginWork($pdo, $next));
        $owner->stopAfterCompositeFailure($first, static function () use ($cleanups): void {
            ++$cleanups->calls;
        });
        self::assertSame(0, $cleanups->calls, 'next scope');

        // Current frame: the root's candidate is not the current subordinate scope's.
        $pdo = self::pdo(true);
        [$owner, $registration, $root] = self::root($pdo);
        // The child's actual terminal handoff as a JoinHost child of the root.
        $joined = Closure::bind(static function (Attempt $bound) use ($registration, $pdo, $first): void {
            $bound->handOff($registration, $pdo, Claim::acquireChildLease($pdo, $registration), false, new MatchedMutationSettlementDTO(Effect::NoMatch, Transaction::HostActive, Disposition::HostActiveConfirmed, null, null, null), $first, null, true, true);
        }, null, Attempt::class);
        $joined($owner->newAttempt());
        self::assertSame($first, $root->candidate, 'Control: the root frame has the candidate.');
        $escaped = self::thrown(static fn() => $owner->scope(static function (Owner $scope) use ($first, $cleanups): void {
            $scope->stopAfterCompositeFailure($first, static function () use ($cleanups): void {
                ++$cleanups->calls;
            });
        }));
        self::assertSame(0, $cleanups->calls, 'current frame');
        self::assertSame($first, $escaped, 'The reported primary is the scope\'s recorded first.');
        self::assertSame([], $pdo->calls);
    }

    public function testAnInterruptedBasicAdmissionIsFencedThroughTheActualProtectedLifecycle(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $registration = self::registration($owner);
        $frame = new Frame(false, false, Claim::acquireLease($pdo, $registration));
        $ran = new CompositeCallCounter();
        $pdo->onEvent = static function (string $event): void {
            if (str_starts_with($event, 'query:probe:')) {
                Fiber::suspend('inside the admission read');
            }
        };
        // Internal test seam: the owner's own private lifecycle, with an admission that performs a real driver read.
        $admit = static function () use ($pdo, $frame): array {
            [$session] = (new MatchedMutationDriver($pdo, static fn(): bool => Claim::isProofGateOpen($pdo, $frame)))->inspect(Stage::Probe);

            return $session;
        };
        $run = Closure::bind(static fn(Owner $bound): mixed => $bound->runFrame($pdo, $registration, $frame, static function () use ($ran): string {
            ++$ran->calls;

            return 'payload';
        }, $admit), null, Owner::class);
        $fiber = new Fiber(static fn() => $run($owner));
        self::assertSame('inside the admission read', $fiber->start());
        $seen = $pdo->calls;
        unset($fiber);
        gc_collect_cycles();

        self::assertSame(0, $ran->calls, 'The callback never ran.');
        self::assertTrue($owner->isStopped(), 'The interrupted admission fenced the frame.');
        self::assertSame($seen, $pdo->calls, 'No further driver call.');
        self::assertFalse(Claim::isFrameGateOpen($pdo, $frame));
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::thrown(static fn() => $owner->scope(static fn(): int => 1)));
    }

    public function testAnInterruptedSubordinateHandbackProofFencesTheScopeAndTheRootSendsNothing(): void
    {
        $pdo = self::pdo(true);
        [$owner, $registration, $root, $lease] = self::root($pdo);
        $pdo->onEvent = static function (string $event): void {
            if (str_starts_with($event, 'query:probe:')) {
                Fiber::suspend('inside the handback proof');
            }
        };
        $fiber = new Fiber(static fn() => $owner->scope(static fn(): string => 'payload'));
        self::assertSame('inside the handback proof', $fiber->start());
        $seen = $pdo->calls;
        unset($fiber);
        gc_collect_cycles();

        self::assertTrue($owner->isStopped());
        self::assertSame($seen, $pdo->calls);
        self::assertFalse(Claim::isFrameGateOpen($pdo, $root), 'The root frame is not usable again.');
        Claim::leaveRootCallback($pdo, $lease);
        self::assertFalse(Claim::isRootGateOpen($pdo, $lease), 'The root sends nothing more.');
    }

    public function testAScopeThatReturnsAfterAStopWithNoRecordedCauseFailsWithTheLibrarysOwnException(): void
    {
        $pdo = self::pdo(true);
        [$owner, , $root] = self::root($pdo);
        // A stop recorded without any Throwable (as by another participant's authority loss): no cause is alive.
        $escaped = self::thrown(static fn() => $owner->scope(static function () use ($pdo): string {
            Claim::stopAuthority($pdo);

            return 'payload';
        }));

        self::assertInstanceOf(TransactionExecutionException::class, $escaped);
        self::assertSame('The resource scope was stopped or left work unfinished and returns no payload.', $escaped->getMessage());
        self::assertSame($escaped, $root->stopFirst, 'The fallback is the recorded first from now on.');
        self::assertSame([], $pdo->calls, 'No proof and no other driver call.');
    }

    /** @return iterable<string, array{string}> */
    public static function completedProofFailures(): iterable
    {
        yield 'probe read returned false' => ['returned-false'];
        yield 'detected session mismatch' => ['mismatch'];
        yield 'external driver Throwable' => ['external'];
    }

    /**
     * Lead R3 F143-05: a hostWork boundary proof that completed by throwing is over, not pending. The Host catches its
     * exact failure inside the still-current scope, reports it, and rethrows it: the report gets zero cleanup and no
     * lifecycle refusal, the stop stays, and nothing reaches the driver afterwards. SIMULATED: seeded Basic frame, actual
     * owner methods, scripted driver.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('completedProofFailures')]
    public function testACompletedHostWorkProofFailureCanBeReportedWithZeroCleanupAndItsExactFirstRethrown(string $case): void
    {
        $pdo = self::pdo();
        [$owner, , $frame] = self::basic($pdo);
        $external = new PDOException('server gone');
        match ($case) {
            'returned-false' => $pdo->faults['query:probe'] = false,
            'mismatch' => $pdo->sessionValues['probe:2'] = [99, 1, '8.4.13', $pdo->sqlMode, 1, 1],
            default => $pdo->faults['query:probe'] = $external,
        };
        $cleanups = new CompositeCallCounter();
        $reported = null;
        $first = null;
        try {
            try {
                $owner->hostWork(static fn(): string => 'trusted work done');
            } catch (Throwable $caught) {
                $first = $caught;
                $reported = self::thrown(static fn() => $owner->stopAfterCompositeFailure($caught, static function () use ($cleanups): void {
                    ++$cleanups->calls;
                }));

                throw $caught;
            }
        } catch (Throwable $escaped) {
            self::assertSame($first, $escaped, 'The exact first escapes.');
        }

        self::assertNotNull($first);
        self::assertNull($reported, 'No manufactured lifecycle refusal for a completed proof failure.');
        self::assertSame(0, $cleanups->calls, 'A proof failure is never qualified.');
        if ($case === 'external') {
            self::assertSame($external, $first, 'The external Throwable is unchanged.');
        } else {
            self::assertInstanceOf(TransactionExecutionException::class, $first);
        }
        self::assertSame($first, $frame->stopFirst, 'The exact first stays the recorded cause.');
        self::assertTrue($owner->isStopped());
        self::assertFalse(Claim::isPhaseBusy($pdo), 'The completed proof is no longer pending.');
        self::assertFalse(Claim::isFrameGateOpen($pdo, $frame), 'No clearance: the frame stays stopped.');
        $seen = $pdo->calls;
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::thrown(static fn() => $owner->hostWork(static fn() => null)));
        self::assertSame($seen, $pdo->calls, 'Nothing reaches the driver afterwards.');
        self::assertSame([], $pdo->controls);
    }

    public function testAnActualSubordinateScopeEscapesTheExactFirstAfterReportingACompletedProofFailure(): void
    {
        $pdo = self::pdo(true);
        [$owner, , $root, $lease] = self::root($pdo);
        $pdo->faults['query:probe'] = false; // The hostWork boundary proof's read returns failure.
        $cleanups = new CompositeCallCounter();
        $escaped = self::thrown(static fn() => $owner->scope(static function (Owner $scope) use ($cleanups): string {
            try {
                $scope->hostWork(static fn(): int => 1);
            } catch (Throwable $first) {
                $scope->stopAfterCompositeFailure($first, static function () use ($cleanups): void {
                    ++$cleanups->calls;
                });

                throw $first;
            }

            return 'payload';
        }));

        self::assertInstanceOf(TransactionExecutionException::class, $escaped, 'The exact proof failure, not a lifecycle refusal.');
        self::assertSame('The Host work boundary proof could not be confirmed.', $escaped->getMessage());
        self::assertSame($escaped, $root->stopFirst, 'The root names the same first cause.');
        self::assertSame(0, $cleanups->calls);
        self::assertSame(['query:probe'], array_values(array_filter($pdo->calls, static fn(string $call): bool => str_starts_with($call, 'query:'))), 'One failed proof read; no scope handback proof or root end afterwards.');
        Claim::leaveRootCallback($pdo, $lease);
        self::assertFalse(Claim::isRootGateOpen($pdo, $lease), 'The root sends nothing more.');
        self::assertSame([], $pdo->controls);
    }

    /** @return iterable<string, array{array<string, Throwable|false>}> */
    public static function preChildReadFailures(): iterable
    {
        yield 'trusted read fetch threw' => [['fetch:hostread' => new PDOException('fetch failed')]];
        yield 'trusted read cursor close failed' => [['close:hostread' => false]];
    }

    /**
     * Lead R3 F143-06, SIMULATED: under a held resource (affirmative acquisition, cursor closed), a distinct trusted
     * read-only decision before any matched operation fails at its fetch or cursor close inside the actual hostWork of an
     * actual subordinate scope. Its exact Throwable is the primary; the report gets zero cleanup; no proof, release, root
     * end or other driver call follows; no matched attempt is created.
     *
     * @param array<string, Throwable|false> $faults
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('preChildReadFailures')]
    public function testAFailedTrustedReadBeforeAnyOperationIsTheExactPrimaryWithZeroCleanupAndNothingAfter(array $faults): void
    {
        $pdo = self::pdo(true);
        $pdo->faults = $faults;
        [$owner, , $root, $lease] = self::root($pdo);
        $cleanups = new CompositeCallCounter();
        $read = static function (PDO $raw): ?string {
            $statement = $raw->query('SELECT v FROM ledger WHERE id = 1');
            if (! $statement instanceof PDOStatement) {
                throw new RuntimeException('The trusted read was not acknowledged.');
            }
            $row = $statement->fetch(PDO::FETCH_NUM);
            if ($statement->closeCursor() !== true) {
                throw new RuntimeException('The trusted read cursor was not released.');
            }

            return is_array($row) && is_scalar($row[0] ?? null) ? (string) $row[0] : null;
        };
        $seen = new CompositeCallCounter();
        $escaped = self::thrown(static fn() => $owner->scope(static function (Owner $scope) use ($pdo, $read, $cleanups, $seen): string {
            $scope->hostWork(static fn(PDO $raw) => self::lockCall($raw, "SELECT GET_LOCK('l', 0)"));
            try {
                $scope->hostWork($read);
            } catch (Throwable $first) {
                $seen->events = $pdo->calls;
                $scope->stopAfterCompositeFailure($first, static function () use ($cleanups): void {
                    ++$cleanups->calls;
                });

                throw $first;
            }

            return 'payload';
        }));

        self::assertNotNull($escaped);
        if (isset($faults['fetch:hostread'])) {
            self::assertSame($faults['fetch:hostread'], $escaped, 'The exact driver Throwable of the trusted read.');
        } else {
            self::assertInstanceOf(RuntimeException::class, $escaped);
            self::assertSame('The trusted read cursor was not released.', $escaped->getMessage());
        }
        self::assertSame($escaped, $root->stopFirst);
        self::assertSame(0, $cleanups->calls, 'No operation receipt: never qualified.');
        self::assertSame($seen->events, $pdo->calls, 'Nothing reached the driver after the failed read.');
        self::assertTrue(str_ends_with($pdo->calls[count($pdo->calls) - 1], ':hostread'));
        self::assertSame([], $pdo->workloadSql, 'No matched attempt was created.');
        Claim::leaveRootCallback($pdo, $lease);
        self::assertFalse(Claim::isRootGateOpen($pdo, $lease), 'No root end follows.');
        self::assertSame([], $pdo->controls);
    }

    public function testATrustedReadBeforeAnyOperationWithItsCursorReleasedLetsTheScopeReleaseAndHandBackNormally(): void
    {
        $pdo = self::pdo(true);
        $pdo->queryRows['hostread'] = []; // A normal missing result: no row, nothing to write.
        [$owner, , $root] = self::root($pdo);
        $payload = $owner->scope(static function (Owner $scope): string {
            $scope->hostWork(static fn(PDO $raw) => self::lockCall($raw, "SELECT GET_LOCK('l', 0)"));
            $found = $scope->hostWork(static function (PDO $raw): ?string {
                $statement = $raw->query('SELECT v FROM ledger WHERE id = 999');
                self::assertInstanceOf(PDOStatement::class, $statement);
                $row = $statement->fetch(PDO::FETCH_NUM);
                self::assertTrue($statement->closeCursor());

                return is_array($row) ? 'found' : null;
            });
            self::assertNull($found, 'Missing: a no-write decision.');
            $scope->hostWork(static fn(PDO $raw) => self::lockCall($raw, "SELECT RELEASE_LOCK('l')"));

            return 'no write';
        });

        self::assertSame('no write', $payload);
        self::assertFalse($owner->isStopped());
        self::assertSame([], $pdo->workloadSql, 'No matched attempt.');
        self::assertTrue(Claim::isFrameGateOpen($pdo, $root), 'The root frame is current and usable after the handback.');
    }

    /** @return iterable<string, array{bool}> */
    public static function unqualifiedReports(): iterable
    {
        yield 'report without a cleanup' => [false];
        yield 'unqualified report with a cleanup' => [true];
    }

    /**
     * Lead R8 F143-08 (a), SIMULATED (seeded Basic frame, actual owner and registry methods): an earlier eligible
     * failure held only by the frame, whose destruction runs Host code that throws. An authentic report of another
     * primary, with or without a cleanup, must record that exact primary and the sticky stop; the cleanup is never
     * called, nothing escapes, and the library does not let go of that reference inside the report.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unqualifiedReports')]
    public function testAnUnqualifiedReportRecordsItsPrimaryAndStopsEvenWhenTheHeldCandidateDestructionThrows(bool $withCleanup): void
    {
        $pdo = self::pdo();
        [$owner, , $frame] = self::basic($pdo);
        $log = new CompositeCallCounter();
        $frame->candidate = new DestructionProbe('earlier eligible failure', $log, static function (): void {
            throw new DuplicateFirst('destruction failed');
        });
        $primary = new LogicException('the reported primary');
        $cleanups = new CompositeCallCounter();
        $seen = $pdo->calls;

        $reported = self::thrown(static fn() => $owner->stopAfterCompositeFailure($primary, $withCleanup ? static function () use ($cleanups): void {
            ++$cleanups->calls;
        } : null));

        self::assertNull($reported, 'Nothing escapes a restriction-only report.');
        self::assertSame(0, $cleanups->calls, 'Unqualified: the cleanup never runs.');
        self::assertSame($primary, $frame->stopFirst, 'The exact primary is recorded.');
        self::assertTrue($owner->isStopped());
        self::assertTrue(Claim::isStopped($pdo), 'The sticky stop is recorded.');
        self::assertNull($frame->candidate);
        self::assertFalse(Claim::isFrameGateOpen($pdo, $frame));
        self::assertSame([], $log->events, 'The library let go of nothing inside the report.');
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::thrown(static fn() => $owner->hostWork(static fn() => null)));
        self::assertSame($seen, $pdo->calls, 'No driver work afterwards.');
        // The seeded frame ends here as its scope would end it: the controlled release returns the destruction failure.
        self::assertInstanceOf(DuplicateFirst::class, $frame->release(true, true));
        self::assertSame(['destroyed:earlier eligible failure'], $log->events);
        self::assertNull($frame->stopFirst);
        self::assertTrue(Claim::isStopped($pdo), 'The sticky stop outlives the release.');
    }

    /**
     * Lead R8 F143-08 (b), SIMULATED (seeded Basic frame, actual hostWork): entering hostWork invalidates the held
     * candidate without running its destruction inside the transition, so a destruction that reenters the owner cannot
     * start overlapping participating work. Control: the hostWork itself runs once and hands back normally.
     */
    public function testEnteringHostWorkLetsNoHeldCandidateDestructionRunParticipatingWorkInsideTheTransition(): void
    {
        $pdo = self::pdo();
        [$owner, , $frame] = self::basic($pdo);
        $log = new CompositeCallCounter();
        $nested = new CompositeCallCounter();
        $frame->candidate = new DestructionProbe('earlier eligible failure', $log, static function () use ($owner, $nested): void {
            try {
                $owner->hostWork(static function () use ($nested): void {
                    ++$nested->calls;
                });
            } catch (Throwable $refused) {
                $nested->events[] = $refused::class;
            }
        });
        $runs = new CompositeCallCounter();

        self::assertSame('done', $owner->hostWork(static function () use ($runs, $log): string {
            ++$runs->calls;
            $runs->events = $log->events;

            return 'done';
        }));

        self::assertSame(1, $runs->calls);
        self::assertSame([], $runs->events, 'No held reference was let go between the entry and the callback.');
        self::assertSame(0, $nested->calls, 'No participating work ran from a destruction inside the transition.');
        self::assertNull($frame->candidate, 'The candidate is invalidated by the hostWork.');
        self::assertFalse($owner->isStopped());
        self::assertTrue(Claim::isFrameGateOpen($pdo, $frame), 'Control: the normal hostWork handback leaves the frame usable.');
    }

    /** @return iterable<string, array{bool}> */
    public static function freshInvocationReleases(): iterable
    {
        yield 'control: the release succeeds' => [false];
        yield 'the release throws' => [true];
    }

    /**
     * Lead R8 F143-08 (b), SIMULATED (seeded Basic frame, actual attempt): a fresh consumed invocation first advances
     * the frame's freshness and invalidates its candidate, then lets go of the retained reference inside its own
     * protected invocation. A throwing destruction is that invocation's exact first Throwable, with its one terminal
     * record (NoAccess: no lease was taken) and no driver work; the frame stays usable.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('freshInvocationReleases')]
    public function testAFreshInvocationPublishesItsTerminalRecordEvenWhenReleasingTheInvalidatedCandidateThrows(bool $throws): void
    {
        $pdo = self::pdo();
        [$owner, , $frame] = self::basic($pdo);
        $log = new CompositeCallCounter();
        $frame->candidate = new DestructionProbe('earlier eligible failure', $log, static function () use ($throws): void {
            if ($throws) {
                throw new DuplicateFirst('destruction failed');
            }
        });
        $attempt = $owner->newAttempt();
        $seen = $pdo->calls;
        // A foreign PDO: the control is refused in memory right after the release.
        $escaped = self::thrown(static fn() => $attempt->runByIdentity(self::pdo(), self::plan(), 1, ['v' => 1]));

        self::assertSame(['destroyed:earlier eligible failure'], $log->events, 'Released inside the invocation.');
        self::assertSame(1, $frame->invocations, 'Freshness advanced before the release.');
        self::assertNull($frame->candidate);
        $settlement = $attempt->settlement();
        self::assertNotNull($settlement, 'The consumed invocation published its terminal record.');
        self::assertSame(Disposition::NoAccess, $settlement->disposition);
        self::assertNotNull($escaped);
        self::assertSame($settlement, $owner->failureOf($attempt, $escaped)?->settlement, 'Its exact first maps to that record.');
        if ($throws) {
            self::assertInstanceOf(DuplicateFirst::class, $escaped, 'The destruction failure is the exact first, unchanged.');
        } else {
            self::assertInstanceOf(InvalidTransactionConfigurationException::class, $escaped);
        }
        self::assertSame($seen, $pdo->calls, 'No driver work.');
        self::assertFalse($owner->isStopped());
        self::assertTrue(Claim::isFrameGateOpen($pdo, $frame));
    }

    /** @return iterable<string, array{bool}> */
    public static function scopeEnds(): iterable
    {
        yield 'control: an ordinary failure' => [false];
        yield 'the retained secondary destruction throws' => [true];
    }

    /**
     * Lead R8 F143-08 (c), SIMULATED root (seeded), actual subordinate scope, report and finalization: a qualified
     * cleanup throws a Throwable whose destruction throws; the frame keeps it as the secondary. When the scope ends with
     * the exact primary escaping, the controlled release of that secondary never replaces the primary or the fence.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('scopeEnds')]
    public function testReleasingARetainedSecondaryAtTheScopeEndNeverReplacesTheEscapingPrimary(bool $throws): void
    {
        $pdo = self::pdo(true);
        [$owner, $registration, $root, $lease] = self::root($pdo);
        $log = new CompositeCallCounter();
        $first = new LogicException('the operation\'s exact first');
        $escaped = self::thrown(static fn() => $owner->scope(static function (Owner $scope) use ($pdo, $registration, $first, $log, $throws): never {
            // SEEDED: the scope's latest operation proved a usable handback with this exact first.
            $current = Claim::currentFrame($pdo, $registration);
            self::assertNotNull($current);
            $current->candidate = $first;
            $scope->stopAfterCompositeFailure($first, static function () use ($log, $throws): void {
                throw new DestructionProbe('cleanup failure', $log, static function () use ($throws): void {
                    if ($throws) {
                        throw new DuplicateFirst('destruction failed');
                    }
                });
            });

            throw $first;
        }));

        self::assertSame($first, $escaped, 'The exact primary escapes the scope.');
        self::assertNull($escaped->getPrevious());
        self::assertSame(['destroyed:cleanup failure'], $log->events, 'The retained secondary was released at the scope end.');
        self::assertSame($first, $root->stopFirst, 'The root names the same first cause.');
        self::assertTrue(Claim::isStopped($pdo), 'The sticky fence stays.');
        Claim::leaveRootCallback($pdo, $lease);
        self::assertFalse(Claim::isRootGateOpen($pdo, $lease));
        self::assertSame([], $pdo->controls);
    }

    /**
     * Lead R8 F143-08, control, SIMULATED root (seeded), actual subordinate scope: a normal handback releases a candidate
     * the frame still held (never reported) only after the authentic handback; a clean release returns the payload.
     */
    /** @return iterable<string, array{bool}> */
    public static function handbackReleases(): iterable
    {
        yield 'control: the release succeeds' => [false];
        yield 'the release throws first' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('handbackReleases')]
    public function testANormalScopeHandbackReleasesItsHeldCandidateOnlyAfterTheHandback(bool $throws): void
    {
        $pdo = self::pdo(true);
        [$owner, $registration, $root, $lease] = self::root($pdo);
        $log = new CompositeCallCounter();
        $payload = null;
        $escaped = self::thrown(static function () use ($owner, $pdo, $registration, $root, $log, $throws, &$payload): void {
            $payload = $owner->scope(static function () use ($pdo, $registration, $root, $log, $throws): string {
                $current = Claim::currentFrame($pdo, $registration);
                self::assertNotNull($current);
                $current->candidate = new DestructionProbe('unreported failure', $log, static function () use ($pdo, $root, $log, $throws): void {
                    $log->events[] = Claim::isFrameGateOpen($pdo, $root) ? 'root usable' : 'root closed';
                    if ($throws) {
                        throw new DuplicateFirst('release failed');
                    }
                });

                return 'payload';
            });
        });

        if ($throws) {
            self::assertInstanceOf(DuplicateFirst::class, $escaped, 'The first release failure escapes itself.');
            self::assertNull($escaped->getPrevious());
            self::assertNull($payload, 'No payload with a failure.');
        } else {
            self::assertNull($escaped);
            self::assertSame('payload', $payload);
        }
        self::assertSame(['destroyed:unreported failure', 'root usable'], $log->events, 'Released after the authentic handback restored the root.');
        self::assertFalse($owner->isStopped(), 'The handback stands.');
        self::assertTrue(Claim::isFrameGateOpen($pdo, $root));
    }

    /**
     * Lead R9 F143-08 (1), SIMULATED (seeded Basic frame, actual attempts and owner methods): while a fresh attempt
     * lets go of the frame's invalidated references, every participating access is refused in memory and nothing reaches
     * the driver; a nested invocation still counts as fresher, so the outer operation's lease stays bound to its own
     * starting invocation (1 of 2) and it can no longer offer a candidate.
     */
    public function testWhileAFreshAttemptReleasesNoParticipatingWorkRunsAndEligibilityStaysWithItsOwnInvocation(): void
    {
        $pdo = self::pdo();
        [$owner, $registration, $frame] = self::basic($pdo);
        $log = new CompositeCallCounter();
        $nested = new CompositeCallCounter();
        $frame->candidate = new DestructionProbe('earlier eligible failure', $log, static function () use ($owner, $pdo, $nested): void {
            $before = count($pdo->calls);
            $nested->events[] = Claim::isPhaseBusy($pdo) ? 'busy' : 'idle';
            $nested->events[] = 'attempt:' . self::thrownClass(static fn() => $owner->newAttempt()->runByIdentity($pdo, self::plan(), 2, ['v' => 2]));
            $nested->events[] = 'hostWork:' . self::thrownClass(static fn() => $owner->hostWork(static function () use ($nested): void {
                ++$nested->calls;
            }));
            $nested->events[] = 'stop:' . self::thrownClass(static fn() => $owner->stopAfterCompositeFailure(new LogicException('nested')));
            $nested->events[] = 'scope:' . self::thrownClass(static fn() => $owner->scope(static function () use ($nested): void {
                ++$nested->calls;
            }));
            $nested->events[] = 'driver calls:' . (count($pdo->calls) - $before);
        });
        // The outer attempt proceeds to its own child lease after the release; the scripted handle then fails the
        // eligibility predicate under the qualified frame (no driver call), which stops the frame as F143-02 requires.
        $outer = self::thrown(static fn() => $owner->newAttempt()->runByIdentity($pdo, self::plan(), 1, ['v' => 1]));
        self::assertInstanceOf(TransactionExecutionException::class, $outer);
        $observed = new CompositeCallCounter();
        $observed->events = ['operation ' . $frame->operationInvocation . ' of ' . $frame->invocations];

        self::assertSame([
            'busy',
            'attempt:' . InvalidTransactionConfigurationException::class,
            'hostWork:' . TransactionLifecycleException::class,
            'stop:' . TransactionLifecycleException::class,
            'scope:' . TransactionLifecycleException::class,
            'driver calls:0',
        ], $nested->events, 'Every participating access was refused during the release.');
        self::assertSame(0, $nested->calls);
        self::assertSame(['destroyed:earlier eligible failure'], $log->events);
        self::assertSame(['operation 1 of 2'], $observed->events, 'The outer operation is bound to its own invocation; the nested one is fresher.');
        self::assertNull($frame->candidate, 'Only the latest invocation could ever become eligible.');
        self::assertSame([], $pdo->calls, 'No driver work during or after the release.');
        self::assertFalse(Claim::isPhaseBusy($pdo), 'The release phase ended.');
        unset($registration);
    }

    /**
     * Lead R9 F143-08 (2), SIMULATED root (seeded), actual subordinate scope: a cleanup suspended in a Fiber resumes
     * after its scope was fenced and its frame ended, then throws a Throwable whose destruction throws. The library lets
     * go of that late secondary under control: nothing escapes the continuation, no driver call, the stop stays.
     */
    public function testALateCleanupAfterItsFrameEndedKeepsItsSecondaryUnderControl(): void
    {
        $pdo = self::pdo(true);
        [$owner, $registration, $root, $lease] = self::root($pdo);
        $holder = new CompositeFiberHolder();
        $first = new LogicException('first');
        $log = new CompositeCallCounter();
        $escaped = self::thrown(static fn() => $owner->scope(static function (Owner $scope) use ($pdo, $registration, $holder, $first, $log): string {
            $operation = Claim::acquireChildLease($pdo, $registration);
            Claim::releaseChildLease($pdo, $operation);
            Claim::offerCandidate($pdo, $operation, $first);
            $holder->fiber = new Fiber(static function () use ($scope, $first, $log): void {
                $scope->stopAfterCompositeFailure($first, static function () use ($log): void {
                    Fiber::suspend('cleanup pending');

                    throw new DestructionProbe('late cleanup failure', $log, static function (): void {
                        throw new DuplicateFirst('destruction failed');
                    });
                });
            });
            $holder->fiber->start();

            return 'payload';
        }));
        self::assertSame($first, $escaped);
        $fiber = $holder->fiber;
        self::assertNotNull($fiber);
        $late = self::thrown(static function () use ($fiber): void {
            $fiber->resume();
        });

        self::assertNull($late, 'Nothing escapes the late cleanup continuation.');
        self::assertSame(['destroyed:late cleanup failure'], $log->events, 'Let go of under control.');
        self::assertSame([], $pdo->calls);
        self::assertTrue(Claim::isStopped($pdo));
        Claim::leaveRootCallback($pdo, $lease);
        self::assertFalse(Claim::isRootGateOpen($pdo, $lease));
        unset($root);
    }

    /**
     * Lead R9 F143-08 (2), SIMULATED root (seeded), actual subordinate scope: a hostWork suspended in a Fiber resumes
     * after its frame ended and returns a payload whose destruction throws. The library withholds that payload and lets
     * go of it under control, so the recorded cause escapes, never the destruction failure.
     */
    public function testALateHostWorkPayloadIsLetGoOfWithoutReplacingTheEscapingCause(): void
    {
        $pdo = self::pdo(true);
        [$owner, , $root, $lease] = self::root($pdo);
        $holder = new CompositeFiberHolder();
        $log = new CompositeCallCounter();
        $escaped = self::thrown(static fn() => $owner->scope(static function (Owner $scope) use ($holder, $log): string {
            $holder->fiber = new Fiber(static function () use ($scope, $log): void {
                $scope->hostWork(static function () use ($log): DestructionProbe {
                    Fiber::suspend('hostWork pending');

                    return new DestructionProbe('late payload', $log, static function (): void {
                        throw new DuplicateFirst('destruction failed');
                    });
                });
            });
            $holder->fiber->start();

            return 'payload';
        }));
        self::assertInstanceOf(TransactionExecutionException::class, $escaped);
        $fiber = $holder->fiber;
        self::assertNotNull($fiber);
        $late = self::thrown(static function () use ($fiber): void {
            $fiber->resume();
        });

        self::assertNotNull($late, 'A late continuation is refused.');
        self::assertNotInstanceOf(DuplicateFirst::class, $late, 'The payload destruction never replaces the escaping cause.');
        self::assertNotInstanceOf(DuplicateFirst::class, $late->getPrevious());
        self::assertSame(['destroyed:late payload'], $log->events);
        self::assertSame([], $pdo->calls);
        self::assertFalse(Claim::isFrameGateOpen($pdo, $root));
        Claim::leaveRootCallback($pdo, $lease);
        self::assertFalse(Claim::isRootGateOpen($pdo, $lease));
    }

    /** @return iterable<string, array{string}> */
    public static function pendingPhases(): iterable
    {
        yield 'hostWork callback pending' => ['callback'];
        yield 'hostWork proof pending' => ['proof'];
    }

    /**
     * Lead R10 F143-08 (1), SIMULATED (seeded Basic frame, actual hostWork and attempts): a fresh attempt that starts
     * while a hostWork of its frame is pending (in its callback or in its proof read) records its freshness and is
     * refused before any lease, but never lets go of the frame's held references then: the pending phase keeps its
     * right to complete and its own result, and nothing a release could run reaches it. The invalidated reference stays
     * held until a later fresh invocation finds the frame idle.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pendingPhases')]
    public function testAFreshAttemptLeavesAPendingPhaseItsRightToCompleteAndReleasesOnlyFromIdle(string $phase): void
    {
        $pdo = self::pdo();
        [$owner, $registration, $frame] = self::basic($pdo);
        $holder = new CompositeFiberHolder();
        $log = new CompositeCallCounter();
        $frame->candidate = new DestructionProbe('earlier eligible failure', $log, static function () use ($holder, $pdo, $log): void {
            $fiber = $holder->fiber;
            $pending = $fiber !== null && $fiber->isSuspended();
            $log->events[] = 'released with ' . ($pending ? 'the phase pending' : 'nothing pending');
            if ($pending) {
                $before = count($pdo->calls);
                $fiber->resume();
                $log->events[] = 'the continuation reached the driver ' . (count($pdo->calls) - $before) . ' times';
            }
        });
        $suspended = new CompositeCallCounter();
        if ($phase === 'proof') {
            $pdo->onEvent = static function (string $event) use ($suspended): void {
                if ($suspended->calls === 0 && str_starts_with($event, 'query:probe:')) {
                    ++$suspended->calls;
                    Fiber::suspend('pending');
                }
            };
        }
        $holder->fiber = new Fiber(static fn() => $owner->hostWork(static function () use ($phase): string {
            if ($phase === 'callback') {
                Fiber::suspend('pending');
            }

            return 'hostWork result';
        }));
        self::assertSame('pending', $holder->fiber->start());

        $refused = self::thrown(static fn() => $owner->newAttempt()->runByIdentity($pdo, self::plan(), 1, ['v' => 1]));
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, $refused, 'Refused before any lease while the phase is pending.');
        self::assertSame([], $log->events, 'Still held, invalidated, while the phase is pending.');
        self::assertSame(1, $frame->invocations, 'The refused invocation still counts as fresher.');
        self::assertNull($frame->candidate);

        $fiber = $holder->fiber;
        $fiber->resume();
        self::assertTrue($fiber->isTerminated());
        self::assertSame('hostWork result', $fiber->getReturn(), 'The pending phase completes with its own result.');
        self::assertFalse($owner->isStopped());
        self::assertSame([], $log->events);

        self::thrown(static fn() => $owner->newAttempt()->runByIdentity($pdo, self::plan(), 2, ['v' => 2]));
        self::assertSame(['destroyed:earlier eligible failure', 'released with nothing pending'], $log->events, 'Released by a later fresh invocation from idle.');
        self::assertSame('operation 2 of 2', 'operation ' . $frame->operationInvocation . ' of ' . $frame->invocations);
        unset($registration);
    }

    /**
     * Lead R10 F143-08 (1), SIMULATED root (seeded), actual subordinate scope and attempt: an invocation suspended
     * inside its own release finds, when it continues, that the frame it began in is no longer current (SIMULATED by
     * closing that frame). It is refused: it never binds itself to the root's frame or takes a lease there, and nothing
     * reaches the driver.
     */
    public function testAnInvocationWhoseFrameEndedDuringItsReleaseNeverBindsItselfToAnotherFrame(): void
    {
        $pdo = self::pdo(true);
        [$owner, $registration, $root, $lease] = self::root($pdo);
        $holder = new CompositeFiberHolder();
        $log = new CompositeCallCounter();
        $observed = new CompositeCallCounter();
        self::thrown(static fn() => $owner->scope(static function (Owner $scope) use ($pdo, $registration, $root, $holder, $log, $observed): string {
            $current = Claim::currentFrame($pdo, $registration);
            self::assertNotNull($current);
            self::assertNotSame($root, $current);
            $current->candidate = new DestructionProbe('held', $log, static function (): void {
                Fiber::suspend('inside the release');
            });
            $holder->fiber = new Fiber(static fn() => $scope->newAttempt()->runByIdentity($pdo, self::plan(), 1, ['v' => 1]));
            self::assertSame('inside the release', $holder->fiber->start());
            Claim::closeFrame($pdo, $current);
            self::assertSame($root, Claim::currentFrame($pdo, $registration));
            $before = count($pdo->calls);
            $fiber = $holder->fiber;
            $observed->events[] = 'continued: ' . self::thrownClass(static function () use ($fiber): void {
                $fiber->resume();
            });
            $observed->events[] = 'driver calls: ' . (count($pdo->calls) - $before);
            $observed->events[] = 'root operation: ' . ($root->operation === null ? 'none' : 'bound');

            return 'payload';
        }));

        self::assertSame([
            'continued: ' . InvalidTransactionConfigurationException::class,
            'driver calls: 0',
            'root operation: none',
        ], $observed->events, 'No rebinding to another frame or lease.');
        self::assertSame(['destroyed:held'], $log->events);
        Claim::leaveRootCallback($pdo, $lease);
        unset($root);
    }

    /**
     * Lead R10 F143-08 (2), SIMULATED root (seeded), actual subordinate scope: a Fiber abandoned inside the scope's
     * frame release after its authentic handback lets go of what is left and of the payload under control: no Throwable
     * of that escapes the unwinding, and the handback stands.
     */
    public function testAFiberAbandonedInsideAScopeReleaseAfterItsHandbackLetsGoOfTheRestUnderControl(): void
    {
        $pdo = self::pdo(true);
        [$owner, $registration, $root, $lease] = self::root($pdo);
        $log = new CompositeCallCounter();
        $fiber = new Fiber(static fn() => $owner->scope(static function () use ($pdo, $registration, $log): DestructionProbe {
            $current = Claim::currentFrame($pdo, $registration);
            self::assertNotNull($current);
            $current->candidate = new DestructionProbe('suspending', $log, static function (): void {
                Fiber::suspend('inside the release');
            });
            $current->secondary = new DestructionProbe('rest', $log, static function (): void {
                throw new DuplicateFirst('rest failed');
            });

            return new DestructionProbe('payload', $log, static function (): void {
                throw new DuplicateFirst('payload failed');
            });
        }));
        self::assertSame('inside the release', $fiber->start());
        self::assertSame(['destroyed:suspending'], $log->events);
        $escaped = self::thrown(static function () use (&$fiber): void {
            $fiber = null;
            gc_collect_cycles();
        });

        self::assertNull($escaped, 'Nothing escapes the unwinding.');
        self::assertSame(['destroyed:suspending', 'destroyed:rest', 'destroyed:payload'], $log->events);
        self::assertFalse($owner->isStopped(), 'The handback stands.');
        self::assertTrue(Claim::isFrameGateOpen($pdo, $root));
        Claim::leaveRootCallback($pdo, $lease);
    }

    /**
     * Lead R10 F143-08 (2), CONTROL (seeded Basic frame, actual hostWork): a Fiber abandoned inside the hostWork proof
     * read lets go of the withheld result under control; its destruction failure escapes nothing and the stop stays.
     */
    public function testAFiberAbandonedInsideTheHostWorkProofLetsGoOfItsWithheldResultUnderControl(): void
    {
        $pdo = self::pdo();
        [$owner, , $frame] = self::basic($pdo);
        $log = new CompositeCallCounter();
        $pdo->onEvent = static function (string $event): void {
            if (str_starts_with($event, 'query:probe:')) {
                Fiber::suspend('inside the proof');
            }
        };
        $fiber = new Fiber(static fn() => $owner->hostWork(static fn(): DestructionProbe => new DestructionProbe('withheld result', $log, static function (): void {
            throw new DuplicateFirst('destruction failed');
        })));
        self::assertSame('inside the proof', $fiber->start());
        self::assertSame([], $log->events);
        $escaped = self::thrown(static function () use (&$fiber): void {
            $fiber = null;
            gc_collect_cycles();
        });

        self::assertNull($escaped, 'Nothing escapes the unwinding.');
        self::assertSame(['destroyed:withheld result'], $log->events);
        self::assertTrue($owner->isStopped());
        self::assertFalse(Claim::isFrameGateOpen($pdo, $frame));
    }

    /**
     * Lead R11 F143-08 (2), SIMULATED root (seeded), actual subordinate scope: the scope's callback records a stop and
     * returns a payload, so the scope is fenced and withholds it. The first suspension happens inside that failure
     * path's own release of what the frame retained, and the Fiber is abandoned: the unwinding still lets go of the
     * rest and of the withheld payload under control, nothing escapes, and the stop stays.
     */
    public function testAFiberAbandonedInsideAFencedScopeReleaseStillLetsGoOfTheRestAndTheWithheldPayload(): void
    {
        $pdo = self::pdo(true);
        [$owner, $registration, $root, $lease] = self::root($pdo);
        $log = new CompositeCallCounter();
        $primary = new LogicException('primary');
        $fiber = new Fiber(static fn() => $owner->scope(static function (Owner $scope) use ($pdo, $registration, $log, $primary): DestructionProbe {
            $current = Claim::currentFrame($pdo, $registration);
            self::assertNotNull($current);
            $current->candidate = new DestructionProbe('suspending', $log, static function (): void {
                Fiber::suspend('inside the failure release');
            });
            $current->secondary = new DestructionProbe('rest', $log, static function (): void {
                throw new DuplicateFirst('rest failed');
            });
            $scope->stopAfterCompositeFailure($primary);

            return new DestructionProbe('payload', $log, static function (): void {
                throw new DuplicateFirst('payload failed');
            });
        }));
        self::assertSame('inside the failure release', $fiber->start());
        self::assertSame(['destroyed:suspending'], $log->events);
        self::assertTrue(Claim::isStopped($pdo), 'The stop was recorded before the release.');
        $escaped = self::thrown(static function () use (&$fiber): void {
            $fiber = null;
            gc_collect_cycles();
        });

        self::assertNull($escaped, 'Nothing escapes the unwinding.');
        self::assertSame(['destroyed:suspending', 'destroyed:rest', 'destroyed:payload'], $log->events, 'The rest and the withheld payload, under control.');
        self::assertTrue(Claim::isStopped($pdo), 'The stop stays.');
        self::assertFalse(Claim::isFrameGateOpen($pdo, $root));
        Claim::leaveRootCallback($pdo, $lease);
    }
}
