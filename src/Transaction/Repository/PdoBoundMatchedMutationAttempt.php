<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use PDO;
use SensitiveParameter;
use Throwable;

/**
 * One fresh, one-shot matched identity mutation bound to its {@see PdoMatchedMutationOwner} and that
 * owner's exact PDO object. Added in 1.2.0, absent from 1.1.0. Obtain it only from
 * {@see PdoMatchedMutationOwner::newAttempt()}; it has no public constructor and no other source of
 * authority.
 *
 * It runs the same matched window as {@see PdoSafeMatchedMutationAttempt::runByIdentity()}, on the same
 * engine, with the same plans, domains, admission rules, strict or guarded non-strict profile, result and
 * {@see MatchedMutationSettlementDTO}. Standalone, outside every owning frame of its owner (Basic), it is Owned: it
 * starts its own transaction on an idle connection with autocommit enabled and ends it explicitly. There, an
 * explicit JoinHost, and any connection that already has an active transaction, are refused; there is no hidden
 * join and no fallback. Inside the authentic current callback of the same owner's {@see PdoBoundMatchedMutationTransaction}
 * the same attempt is a sequential child instead: an automatic (null) or explicit JoinHost ownership joins the
 * root's transaction, an explicit Owned is refused, and a true result is PendingHost, never committed. Inside
 * the authentic current callback of the same owner's Basic resource scope it stays a Basic Owned operation (the
 * existing matched Owned window without a witness: its own START and explicit end, a true committed by that end) but
 * runs under one sequential operation lease of that scope instead of the exclusive lease; its handback releases only
 * that operation lease, never the scope's, and the scope itself sends no transaction control. A witness savepoint
 * belongs only to the generic transaction attempt and the root. Inside a subordinate scope of a root it is a JoinHost
 * child of that root as above. In any frame its admission must observe the session the frame verified, in the
 * frame's expected state: another session, a contradicting transaction state or a failed eligibility predicate under
 * that already qualified frame is a loss of the frame's resource (DiscardRequired, retired), never a NoAccess
 * refusal. It adds no legacy integer-key `run()` entry point; {@see self::runByIntegerLookup()} is the same window
 * for a one-column integer plan that also sends the locked read for a canonical value outside the declared range and
 * returns false for it only after that read is actually empty and every existing proof, the settlement and the
 * authentic handoff succeed; a row returned there, or any failure on the way, is never an absence.
 *
 * Its first call is consumed before any library validation, binding or authority check. It then checks,
 * in memory and without any driver call, that the PDO is exactly the owner's PDO, in every context. Standalone,
 * outside every owning frame, it then checks that no other participant holds, has retired or has claimed the
 * connection, takes the owner's exclusive lease in memory, and proves eligibility and an idle session under that lease before any
 * transaction control. The mode (Basic or child) is selected at invocation, not when the attempt is issued;
 * issuing it performs no I/O and takes no lease. Inside the authentic current callback of the same
 * owner's root it instead takes one sequential child lease under the root's lease, never the root lease itself,
 * and inside a resource scope of the owner one sequential operation lease under that scope's lease. Any fresh
 * invocation, even one refused before a lease and even while an earlier operation is pending, invalidates the
 * enclosing frame's cleanup candidate durably: that earlier operation can no longer offer one at its handoff.
 * That invalidation runs inside the consumed invocation's protection; only after it does the frame let go of its
 * invalidated references, and a Throwable of that release is this invocation's exact first failure, with its one
 * terminal record.
 * Every driver interaction after that, including attribute reads, cursor release and diagnostics, first
 * confirms in memory that this exact lease, exclusive or child, is still current.
 *
 * Before the result returns or the failure escapes, its own terminal handoff settles exactly its own
 * lease. While it holds its current lease and no stop or retirement is recorded: a Basic attempt that ended
 * with a confirmed idle connection (IdleConfirmed), a child whose local window ended with the Host
 * transaction confirmed still active (HostActiveConfirmed, which releases only its own child lease), a Basic
 * scope operation that ended IdleConfirmed (which releases only its own operation lease), or an
 * attempt's own known refusal that sent nothing to settle (NoAccess), hands the lease back; any other outcome,
 * including every uncertain one, retires the connection for as long as the PDO object lives. NoAccess means
 * that no workload was admitted: it is no clearance, no proof that no admission read was sent and no
 * ownership of any other claim. A known refusal before any lease was taken touches nothing. When the lease is missing or stale, or a
 * stop is already recorded, the handoff fails closed instead: the stop is recorded, the disposition
 * becomes DiscardRequired and no normal result is published, but the holder may still end its own token.
 * The confirmed COMMIT or ROLLBACK facts stay, and a handoff-only failure after an engine result invents
 * no failure stage, SQLSTATE or driver code (they stay null when none was recorded). Nothing releases or
 * retires another participant's claim, and nothing clears a retirement or a stop. The first Throwable of
 * the operation is kept by exact identity and escapes unchanged.
 *
 * {@see self::settlement()} is null before and during the call, then the same immutable receipt, once, even
 * after a failure. Read it, and act on its disposition, before any further SQL on the PDO. The receipt and
 * the Host action it names belong only to the first invocation and the PDO it used. A child's receipt and its
 * {@see PdoMatchedMutationOwner::failureOf()} evidence describe the child as it returned and are never
 * rewritten by the end of the root.
 *
 * A repeated or reentrant call, and a call on an object that was not issued by an owner, are refused with
 * {@see TransactionLifecycleException} before any driver access, without touching the receipt or any lease.
 * An external Throwable, even of that type, is never reclassified by its type. Objects of this class are not
 * cloneable and are refused on serialization and restoration.
 */
final class PdoBoundMatchedMutationAttempt
{
    private ?MatchedMutationOwnerRegistration $registration = null;

    private bool $started = false;

    /**
     * Authentic terminal record, kept by this attempt only: the one receipt and the exact first Throwable.
     * Published once, by the terminal handoff, before the result returns or the failure escapes.
     */
    private ?MatchedMutationTerminalRecord $terminal = null;

    private function __construct(MatchedMutationOwnerRegistration $registration)
    {
        $this->registration = $registration;
    }

    /**
     * Reads one complete unique identity under a lock before issuing at most one UPDATE, in an owned
     * transaction outside a root, or inside the root's transaction as a child. Register the trusted plan once and pass only the identity and the changed values.
     *
     * @param PDO $pdo Must be the exact PDO object of the owner. Another object is refused before any I/O.
     * @param SafeMatchedIdentityMutationPlan $plan Host-reviewed permanent target, identity domains and allowed columns.
     * @param int|string|array<string, int|string> $identity One value for a single-column plan, or the exact column name => value map in any order. Mixed at runtime so that a bool, float, null or object is refused, never coerced.
     * @param array<array-key, mixed> $assignments Non-empty exact registered names mapped to int, string, bool or null.
     * @param MatchedMutationOwnershipEnum|null $ownership Null selects Owned outside a root and JoinHost (a child) inside the authentic callback of this owner's root. Outside a root an explicit JoinHost is refused; inside a root callback an explicit Owned is refused.
     *
     * @return bool True for an accepted UPDATE of a matched row, including a no-op: after the confirmed commit for a Basic attempt, and PendingHost (not committed) for a child. False for a confirmed absence and a settled window.
     *
     * @throws TransactionLifecycleException If this attempt already started, or was not issued by an owner.
     * @throws InvalidTransactionConfigurationException If the PDO, owner authority, identity, assignment, ownership or connection state is ineligible.
     * @throws MatchedMutationExecutionException For an unacknowledged driver return, unconfirmed execution or settlement, or a lost authority.
     * @throws TransactionExecutionException If the terminal handoff was not an idle confirmation (a Basic attempt) or a confirmed active Host transaction (a child), or the attempt's lease could not be handed back. The library creates it for that final check only when the engine returned without the required disposition or the authentic own handback failed and no earlier first Throwable exists; an earlier first Throwable is preserved.
     * @throws Throwable The first driver or Host throwable is preserved unchanged.
     */
    public function runByIdentity(
        #[SensitiveParameter]
        PDO $pdo,
        SafeMatchedIdentityMutationPlan $plan,
        #[SensitiveParameter]
        mixed $identity,
        #[SensitiveParameter]
        array $assignments,
        ?MatchedMutationOwnershipEnum $ownership = null,
    ): bool {
        return $this->invoke($pdo, $plan, $identity, $assignments, $ownership, false);
    }

    /**
     * The same one-shot matched window as {@see self::runByIdentity()}, for a plan with exactly one integer identity
     * column, which also accepts a canonical integer outside the plan's declared range, sends its read and reports an
     * actually empty read as an absence.
     *
     * The plan's declared range is the Host-reviewed physical domain of the column and is not widened: an integer
     * inside it runs exactly the target, SQL, binding and proof of {@see self::runByIdentity()}. An integer outside it,
     * but inside the BIGINT envelope from -9223372036854775808 to 18446744073709551615, is not refused at admission:
     * the same admission, lease and window run, and the same locking read is sent with the same predicate and lossless
     * typed binding. False is returned only after that read is actually empty with confirmed end of results, cursor
     * release, continuity, acknowledged settlement (NoMatch) and authentic handoff, as for an in-range absence, with no
     * UPDATE; a failure on the way, a failed recovery included, stays that failure and is never turned into false. A
     * row that read returns, even one carrying the exact requested value, is an observed contradiction of the
     * declared-domain and exact-lookup premise (not a proof of unequal values or of a schema cause): it is refused
     * before any UPDATE with {@see MatchedMutationExecutionException} at the Read stage, detected by the library at the
     * target read validation, after which the existing recovery and settlement rules apply, with no guaranteed rollback
     * or clearance. The library neither introspects nor certifies the schema (a wider column can still match an
     * in-range value) and never decides the absence without that read. The caller makes one call for every value and
     * never chooses the out-of-range path: it is computed from the plan.
     *
     * Ownership, the Basic, scope, root-child and subordinate-scope behavior, the strict or guarded non-strict
     * profile, the receipt, the evidence and the terminal handoff are exactly those of {@see self::runByIdentity()}.
     * Both entry points share this attempt's one invocation: a call of either after the first is refused as a repeat.
     *
     * @param PDO $pdo Must be the exact PDO object of the owner. Another object is refused before any I/O.
     * @param SafeMatchedIdentityMutationPlan $plan Host-reviewed plan with exactly one integer identity column; a composite, text or binary plan is refused.
     * @param int|string|array<string, int|string> $identity A canonical int or decimal string, or the exact one-column map. Mixed at runtime so that a float, bool, null, object or non-canonical text is refused, never coerced.
     * @param array<array-key, mixed> $assignments Non-empty exact registered names mapped to int, string, bool or null.
     * @param MatchedMutationOwnershipEnum|null $ownership As for {@see self::runByIdentity()}.
     *
     * @return bool True for an accepted UPDATE of a matched row in the declared range, as for {@see self::runByIdentity()}. False only for an actually empty read, inside or outside the declared range, after every existing proof, the settlement and the authentic handoff succeeded.
     *
     * @throws TransactionLifecycleException If this attempt already started through either entry point, or was not issued by an owner.
     * @throws InvalidTransactionConfigurationException If the PDO, owner authority, plan, identity, assignment, ownership or connection state is ineligible.
     * @throws MatchedMutationExecutionException For a row returned outside the declared range, an unacknowledged driver return, unconfirmed execution or settlement, or a lost authority.
     * @throws TransactionExecutionException As for {@see self::runByIdentity()}.
     * @throws Throwable The first driver or Host throwable is preserved unchanged.
     */
    public function runByIntegerLookup(
        #[SensitiveParameter]
        PDO $pdo,
        SafeMatchedIdentityMutationPlan $plan,
        #[SensitiveParameter]
        mixed $identity,
        #[SensitiveParameter]
        array $assignments,
        ?MatchedMutationOwnershipEnum $ownership = null,
    ): bool {
        return $this->invoke($pdo, $plan, $identity, $assignments, $ownership, true);
    }

    /**
     * The one invocation shared by both entry points: the consumed one-shot state, the authority and admission order,
     * the lease, the gate, the recorder and the terminal handoff are the same for both. Only the identity
     * normalization and, outside the declared range, the target's proof differ for an integer lookup.
     *
     * @param array<array-key, mixed> $assignments
     */
    private function invoke(
        #[SensitiveParameter]
        PDO $pdo,
        SafeMatchedIdentityMutationPlan $plan,
        #[SensitiveParameter]
        mixed $identity,
        #[SensitiveParameter]
        array $assignments,
        ?MatchedMutationOwnershipEnum $ownership,
        bool $integerLookup,
    ): bool {
        $registration = $this->registration;
        if ($registration === null) {
            throw new TransactionLifecycleException('A bound matched mutation attempt must be created by its owner.');
        }
        if ($this->started) {
            throw new TransactionLifecycleException('A bound matched mutation attempt can only be started once.');
        }
        $this->started = true;

        $execution = null;
        $asChild = false;
        $join = false;
        $lease = null;
        $knownRefusal = false;
        $retire = false;
        $first = null;
        // One recorder per operation, owned by this attempt: it names where the first Throwable occurred.
        $recorder = new MatchedMutationFailureRecorder();
        $begun = null;
        try {
            $owned = $registration->connection();
            // Memory only, inside this consumed invocation's protection: it is now the latest operation of the owner's
            // current frame, so an earlier cleanup candidate of that frame is invalidated even if it is refused below.
            // Only then are the invalidated references let go of, in a phase that refuses all participating access; a
            // Throwable of that release is this invocation's exact first failure.
            $begun = $owned === null ? null : TransactionConnectionClaim::beginOperation($owned, $registration);
            $released = $owned === null || $begun === null ? null : TransactionConnectionClaim::releaseInvalidated($owned, $begun[0]);
            unset($owned);
            if ($released !== null) {
                throw $released;
            }
            if ($registration->connection() !== $pdo) {
                throw self::detected($recorder, new InvalidTransactionConfigurationException('The connection is not the owner\'s connection.'), Site::AdmissionAuthority);
            }
            // Memory only: inside the authentic current owning frame of this owner the attempt is a sequential child.
            // The authority relation (a subordinate operation lease under that frame) is separate from transaction
            // ownership: a root's frames join the root transaction, a Basic resource scope's operations stay Owned.
            $relation = TransactionConnectionClaim::parentRelation($pdo, $registration);
            $asChild = $relation !== null;
            $join = $relation === true;
            if ($ownership === MatchedMutationOwnershipEnum::JoinHost && ! $join) {
                throw self::detected($recorder, new InvalidTransactionConfigurationException('A bound matched mutation attempt runs Owned outside a root transaction; JoinHost is refused.'), Site::AdmissionValidation);
            }
            if ($ownership === MatchedMutationOwnershipEnum::Owned && $join) {
                throw self::detected($recorder, new InvalidTransactionConfigurationException('Inside a root transaction a bound matched mutation attempt is a child; Owned is refused.'), Site::AdmissionValidation);
            }
            $outsideDeclaredRange = false;
            try {
                if ($integerLookup) {
                    [$value, $outsideDeclaredRange] = $plan->normalizeIntegerLookup($identity);
                    $values = [$value];
                    unset($value);
                } else {
                    $values = $plan->normalizeIdentity($identity);
                }
                $assigned = $plan->validateAssignments($assignments);
            } catch (InvalidTransactionConfigurationException $invalid) {
                // The plan validators run no Host code: their own exception type is a library detection.
                throw self::detected($recorder, $invalid, Site::AdmissionValidation);
            }
            try {
                $lease = $asChild
                    ? TransactionConnectionClaim::acquireChildLease($pdo, $registration, $begun[0] ?? null, $begun[1] ?? -1)
                    : TransactionConnectionClaim::acquireLease($pdo, $registration);
            } catch (InvalidTransactionConfigurationException $refused) {
                throw self::detected($recorder, $refused, Site::AdmissionAuthority);
            }
            // Under an owning frame the operation's own admission must observe exactly the frame's verified session.
            $enclosing = $asChild ? TransactionConnectionClaim::currentFrame($pdo, $registration) : null;
            if ($enclosing !== null && $enclosing->session === null) {
                $retire = true;

                throw self::detected($recorder, new TransactionExecutionException('The enclosing resource scope has no verified session.'), Site::AdmissionAuthority);
            }
            $gate = $asChild
                ? static fn(): bool => TransactionConnectionClaim::isChildLeaseCurrent($pdo, $lease)
                : static fn(): bool => TransactionConnectionClaim::isLeaseCurrent($pdo, $lease);
            if (! MatchedMutationDriver::eligibleForIdentity($pdo, $gate, $recorder)) {
                if ($enclosing !== null) {
                    // The enclosing frame already qualified this connection: a failed predicate now is a contradiction of
                    // that frame's resource, not a standalone known refusal. Retire the operation; the frame is stopped.
                    $retire = true;

                    throw self::detected($recorder, new TransactionExecutionException('The enclosing resource scope\'s connection no longer qualifies.'), Site::AdmissionEligibility);
                }
                $knownRefusal = true;

                throw self::detected($recorder, new InvalidTransactionConfigurationException('An eligible non-persistent pdo_mysql connection with the default statement class is required.'), Site::AdmissionEligibility);
            }
            $execution = new MatchedMutationExecution($pdo, $gate, $recorder, $enclosing?->session);
            unset($enclosing);
            $matched = $execution->runTarget(
                $outsideDeclaredRange ? MatchedMutationTarget::outsideDeclaredRange($plan, $values[0]) : MatchedMutationTarget::identity($plan, $values),
                $assigned,
                $join ? MatchedMutationOwnershipEnum::JoinHost : MatchedMutationOwnershipEnum::Owned,
                $registration->guardedNonStrict,
            );
            if ($execution->settlement()?->disposition !== ($join ? Disposition::HostActiveConfirmed : Disposition::IdleConfirmed)) {
                $retire = true;

                throw self::detected($recorder, new TransactionExecutionException($join ? 'The bound matched mutation child did not end with a confirmed active Host transaction.' : 'The bound matched mutation did not end with a confirmed idle connection.'), Site::TerminalHandoff);
            }

            return $matched;
        } catch (Throwable $failure) {
            $first = $failure;

            throw $failure;
        } finally {
            $settlement = $execution?->settlement()
                ?? new MatchedMutationSettlementDTO(
                    Effect::NotRun,
                    Transaction::NotObserved,
                    $lease !== null && ! $knownRefusal ? Disposition::DiscardRequired : Disposition::NoAccess,
                    Stage::Admission,
                    null,
                    null,
                );
            $this->handOff($registration, $pdo, $lease, $retire, $settlement, $first, $recorder, $asChild, $join);
        }
    }

    /**
     * Records a Throwable the library itself created at this actual check and returns it for the throw.
     *
     * @template T of Throwable
     * @param T $failure
     * @return T
     */
    private static function detected(MatchedMutationFailureRecorder $recorder, Throwable $failure, Site $site): Throwable
    {
        $recorder->record($failure, Source::LibraryDetected, $site);

        return $failure;
    }

    /**
     * The terminal handoff, memory only. It settles exactly this operation's own lease with an authenticated
     * transition, publishes the one terminal record, and never lets a normal result escape without that handoff.
     * A missing or stale lease fails closed: confirmed COMMIT/ROLLBACK facts stay, the disposition no longer claims
     * a clear connection, nothing of another participant is touched, the owner and the connection are stopped for
     * good (also for attempts it issued earlier). A stop already recorded when finalization starts is treated the
     * same way even if this attempt's own token is still current: it may end its own possession but never
     * publishes clearance, and without a first Throwable the call throws one
     * TransactionExecutionException that is also the terminal record's first Throwable.
     */
    private function handOff(
        MatchedMutationOwnerRegistration $registration,
        #[SensitiveParameter]
        PDO $pdo,
        ?TransactionConnectionLease $lease,
        bool $retire,
        MatchedMutationSettlementDTO $settlement,
        ?Throwable $first,
        ?MatchedMutationFailureRecorder $recorder = null,
        bool $asChild = false,
        bool $join = false,
    ): void {
        $recorder ??= new MatchedMutationFailureRecorder();
        // The actual terminal record is built, in memory, before this operation's own lease is handed back; it is the
        // record published below whenever the handback leaves it unchanged (R3 §3, DEC-051 item 6).
        $proof = new MatchedMutationTerminalRecord($settlement, $first, $first === null ? null : $recorder->evidenceFor($first, $settlement));
        $handedOff = true;
        $clean = false;
        $usable = false;
        if ($lease !== null) {
            // A stop recorded before finalization (also by another registration's loss) is read first: the holder
            // may still end its own possession, but the result can never be published as clearance.
            $stopped = TransactionConnectionClaim::isStopped($pdo);
            // A JoinHost child is clean when its local window is confirmed usable inside the Host (root) transaction; an
            // Owned operation, top-level or under a Basic resource scope, when its idle end is confirmed.
            $usable = ! $retire && $settlement->disposition === ($join ? Disposition::HostActiveConfirmed : Disposition::IdleConfirmed);
            $clean = $usable || (! $retire && $settlement->disposition === Disposition::NoAccess);
            // A child settles only its own child lease and never the root's.
            $handedOff = $clean
                ? ($asChild ? TransactionConnectionClaim::releaseChildLease($pdo, $lease) : TransactionConnectionClaim::releaseLease($pdo, $lease))
                : ($asChild ? TransactionConnectionClaim::retireChildLease($pdo, $lease) : TransactionConnectionClaim::retireLease($pdo, $lease));
            $handedOff = $handedOff && ! $stopped;
            if (! $handedOff) {
                $registration->markAuthorityLost();
                TransactionConnectionClaim::stopAuthority($pdo);
                $settlement = new MatchedMutationSettlementDTO(
                    $settlement->operationOutcome,
                    $settlement->transactionOutcome,
                    Disposition::DiscardRequired,
                    $settlement->failureStage,
                    $settlement->sqlState,
                    $settlement->driverCode,
                );
            }
        }
        // The package's own failure for a missing handoff after a normal engine result is created once, so the
        // terminal record and the thrown object are the same exact Throwable. A first Throwable is never replaced.
        $failure = $first ?? ($handedOff ? null : self::detected($recorder, new TransactionExecutionException('The bound matched mutation could not hand its authority back and the connection is stopped.'), Site::TerminalHandoff));
        if ($asChild && $lease !== null && $failure !== null && (! $clean || ! $handedOff)) {
            // Weak, memory only: lets a root whose callback swallowed this failure name its exact stop cause.
            TransactionConnectionClaim::noteStopCause($pdo, $failure);
        }
        if ($asChild && $lease !== null) {
            // The only source of a composite cleanup eligibility: the exact first Throwable of this operation, after its
            // authentic usable handback (never NoAccess, DiscardRequired, a stop or a missing handoff). Any other end clears it.
            // Bound to exactly this operation's lease: a stale lease, another frame or another owner changes nothing.
            TransactionConnectionClaim::offerCandidate($pdo, $lease, $usable && $handedOff ? $first : null);
        }
        // Published once, finally, in this same memory-only finalization, before the result returns or the failure escapes.
        // The evidence view is built here, in memory, from the exact first Throwable and the same final receipt.
        $this->terminal = $handedOff
            ? $proof
            : new MatchedMutationTerminalRecord($settlement, $failure, $failure === null ? null : $recorder->evidenceFor($failure, $settlement));
        if ($first === null && $failure !== null) {
            throw $failure;
        }
    }

    /**
     * Returns the same terminal receipt without I/O, or null before and during the attempt.
     *
     * It describes only the first attempted invocation and the PDO that invocation used. A later refused call
     * neither changes it nor is covered by it, and it grants no recovery or reuse authority over any PDO.
     */
    public function settlement(): ?MatchedMutationSettlementDTO
    {
        return $this->terminal?->settlement;
    }

    private function __clone() {}

    /**
     * @return array<array-key, mixed>
     *
     * @throws TransactionLifecycleException Always. An attempt is bound to a live connection and its owner.
     */
    public function __serialize(): array
    {
        throw new TransactionLifecycleException('A bound matched mutation attempt cannot be serialized.');
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws TransactionLifecycleException Always, without reading any serialized field.
     */
    public function __unserialize(array $data): void
    {
        throw new TransactionLifecycleException('A bound matched mutation attempt cannot be restored from serialized data.');
    }
}
