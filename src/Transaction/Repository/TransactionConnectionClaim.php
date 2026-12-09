<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\ProtectedTransactionException;
use PDO;
use SensitiveParameter;
use WeakMap;
use WeakReference;

/**
 * The single per-connection authority registry. It claims one PDO object across Protected and Verified
 * checkouts and matched mutation attempts. Safe handoff releases the claim. Retirement keeps a claim
 * until that object is destroyed, so a retained reference cannot attach again.
 *
 * The published exists/acquire/release trio keeps its exact meaning for those legitimate callers. Bound
 * matched mutation participants add four separate facts on the same record: a weak owner registration,
 * one exclusive operation lease, a sticky retirement and a sticky stop for a lost authority. Registration
 * alone claims nothing. An active lease, a retirement or a stop is seen by the legacy trio as an existing
 * claim, and the legacy release never drops any of them. Holding the current lease token is ownership of
 * that token only: while a stop or a retirement is recorded it grants no driver clearance, and the holder
 * can still hand its own token back in memory. A stop never releases, retires or overwrites another
 * holder's lease. A record keeps no strong reference to the connection, the registration
 * or any attempt.
 *
 * @internal
 */
final class TransactionConnectionClaim
{
    /** @var WeakMap<PDO, TransactionConnectionClaimState>|null */
    private static ?WeakMap $claims = null;

    public static function exists(#[SensitiveParameter] PDO $pdo): bool
    {
        return self::state($pdo)?->blocks() === true;
    }

    /** Refuses an already delegated PDO object before granting authority. */
    public static function acquire(#[SensitiveParameter] PDO $pdo): void
    {
        if (self::exists($pdo)) {
            throw new ProtectedTransactionException('The Host connection is already delegated.');
        }
        $state = self::state($pdo) ?? new TransactionConnectionClaimState();
        $state->legacy = true;
        self::store($pdo, $state);
    }

    /** Releases the object claim only for a confirmed handoff. It never touches a lease or a retirement. */
    public static function release(#[SensitiveParameter] PDO $pdo): void
    {
        $state = self::state($pdo);
        if ($state === null) {
            return;
        }
        $state->legacy = false;
        self::prune($pdo, $state);
    }

    /**
     * Registers the one live owner of this exact connection. Memory only. Refused, without any driver call,
     * for a connection that is claimed, leased, retired or already registered to a live owner.
     */
    public static function register(#[SensitiveParameter] PDO $pdo, MatchedMutationOwnerRegistration $registration): void
    {
        $state = self::state($pdo) ?? new TransactionConnectionClaimState();
        if ($state->blocks() || $state->liveRegistration() !== null) {
            self::prune($pdo, $state);

            throw new InvalidTransactionConfigurationException('The connection is already claimed, retired or registered to an owner.');
        }
        $state->registration = WeakReference::create($registration);
        self::store($pdo, $state);
    }

    /**
     * Grants the exclusive operation lease to the current live owner only. A foreign, unregistered, busy,
     * legacy-claimed or retired connection is refused and nothing of another participant is touched.
     */
    public static function acquireLease(#[SensitiveParameter] PDO $pdo, MatchedMutationOwnerRegistration $registration): TransactionConnectionLease
    {
        return self::tryAcquireLease($pdo, $registration)
            ?? throw new InvalidTransactionConfigurationException('The connection is already claimed, retired or registered to another owner.');
    }

    /**
     * The same single acquisition predicate as {@see self::acquireLease()}, answering a refusal with null so a caller
     * can raise it in a frame that carries no PDO. Memory only; a refusal touches nothing of another participant.
     */
    public static function tryAcquireLease(#[SensitiveParameter] PDO $pdo, MatchedMutationOwnerRegistration $registration): ?TransactionConnectionLease
    {
        $state = self::state($pdo);
        if ($state === null || $state->liveRegistration() !== $registration || $registration->hasLostAuthority() || $state->blocks()) {
            return null;
        }
        $state->lease = new TransactionConnectionLease();

        return $state->lease;
    }

    /**
     * In memory only: whether this exact lease is still the connection's active lease and the connection is
     * cleared for driver interaction: neither retired nor stopped. Token identity alone is never clearance; a
     * stopped resource refuses every driver interaction even for the holder of the current token, who can still
     * end its own possession in memory with {@see self::releaseLease()}.
     */
    public static function isLeaseCurrent(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): bool
    {
        $state = self::state($pdo);

        return $state !== null && ! $state->retired && ! $state->stopped && $state->lease === $lease;
    }

    /** In memory only: whether a sticky stop for a lost authority is recorded for this connection object. */
    public static function isStopped(#[SensitiveParameter] PDO $pdo): bool
    {
        return self::state($pdo)?->stopped === true;
    }

    /**
     * Releases exactly this lease after a confirmed handoff. Returns whether that exact transition happened. A
     * retired, missing or foreign lease is never cleared and nothing of another participant is touched.
     */
    public static function releaseLease(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->retired || $state->lease !== $lease) {
            return false;
        }
        $state->lease = null;
        $state->clearPhases();
        self::prune($pdo, $state);

        return true;
    }

    /**
     * Retires the connection for as long as the object lives, on behalf of exactly this lease. Returns whether
     * that exact transition happened; a missing or foreign lease changes nothing.
     */
    public static function retireLease(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->lease !== $lease) {
            return false;
        }
        $state->lease = null;
        $state->clearPhases();
        $state->retired = true;

        return true;
    }

    /**
     * Records the sticky restriction of a lost authority from this same registry, whether or not a record for
     * the connection still exists. It touches no lease, no retirement and no legacy claim of anyone, so a lease
     * held by another participant can still be handed back by its holder.
     */
    public static function stopAuthority(#[SensitiveParameter] PDO $pdo): void
    {
        $state = self::state($pdo) ?? new TransactionConnectionClaimState();
        $state->stopped = true;
        self::store($pdo, $state);
    }

    /**
     * Root gate, memory only: this exact lease is current and cleared, and nothing is pending: no child, subordinate
     * scope, hostWork, cleanup or boundary proof, and the root is not inside its callback phase. The root performs
     * driver I/O only while this is true.
     */
    public static function isRootGateOpen(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): bool
    {
        $state = self::state($pdo);

        return $state !== null && ! $state->retired && ! $state->stopped && $state->lease === $lease && ! $state->rootCallback
            && $state->scope === null && self::idle($state);
    }

    /**
     * Opens the callback phase for exactly this current root lease. Returns whether it opened. The optional frame becomes
     * the current owning frame of the callback, the parent of its children, resource scope and hostWork.
     */
    public static function enterRootCallback(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease, ?MatchedMutationResourceFrame $frame = null): bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->retired || $state->stopped || $state->lease !== $lease || $state->rootCallback
            || $state->scope !== null || ! self::idle($state) || $state->liveFrame() !== null
        ) {
            return false;
        }
        $state->rootCallback = true;
        $state->frame = $frame === null ? null : WeakReference::create($frame);

        return true;
    }

    /**
     * Ends the callback phase of exactly this root lease. Pending facts (a subordinate scope, a child, hostWork, cleanup
     * or a boundary proof) are never cleared here: they keep the root gate closed.
     */
    public static function leaveRootCallback(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): void
    {
        $state = self::state($pdo);
        if ($state !== null && $state->lease === $lease) {
            $state->rootCallback = false;
            $state->frame = null;
        }
    }

    /** In memory only: whether this live owner's root is inside its callback phase on this connection. */
    public static function isRootCallbackActive(#[SensitiveParameter] PDO $pdo, MatchedMutationOwnerRegistration $registration): bool
    {
        $state = self::state($pdo);

        return $state !== null && $state->rootCallback && $state->lease !== null && $state->liveRegistration() === $registration;
    }

    /**
     * In memory only: whether an authentic owning frame of this live owner is in its work phase on this connection, and
     * which transaction relation its operations have. Null: no owning frame (a top-level Basic attempt). True: a root
     * callback or its subordinate resource scope (operations join the root transaction). False: a Basic resource scope
     * (operations are Owned under the scope's resource lease). It grants nothing; the lease acquisition decides.
     */
    public static function parentRelation(#[SensitiveParameter] PDO $pdo, MatchedMutationOwnerRegistration $registration): ?bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->lease === null || $state->liveRegistration() !== $registration || ! self::parentOpen($state)) {
            return null;
        }

        $frame = $state->liveFrame();

        // A root callback without a frame (an internal caller that passed none) is a root relation.
        return $frame === null ? true : $frame->joinsHost;
    }

    /**
     * Memory only, at the start of a fresh first invocation of a bound attempt of this owner, before any validation or
     * acquisition: the latest operation of the owner's current frame is now this one, so any earlier cleanup candidate
     * of that frame is invalidated, whether this invocation is later refused or not. Another owner's frame, issuance,
     * read-only evidence and a refused repeat of a consumed attempt never reach it.
     *
     * Returns that frame and this invocation's own freshness number, which the attempt hands to
     * {@see self::acquireChildLease()} so its eligibility stays with exactly this invocation in exactly this frame.
     * Nothing is let go of here: {@see self::releaseInvalidated()} does that afterwards.
     *
     * @return array{MatchedMutationResourceFrame, int}|null
     */
    public static function beginOperation(#[SensitiveParameter] PDO $pdo, MatchedMutationOwnerRegistration $registration): ?array
    {
        $frame = self::currentFrame($pdo, $registration);
        if ($frame === null) {
            return null;
        }
        // Durable: a pending earlier operation of this frame can no longer offer a candidate at its own handoff.
        $invocation = ++$frame->invocations;
        $frame->invalidateCandidate();

        return [$frame, $invocation];
    }

    /**
     * After {@see self::beginOperation()} recorded the freshness and the invalidation, and from inside the attempt's
     * protected invocation: lets go of this current frame's invalidated references only while that frame is idle (no
     * child, hostWork, cleanup, proof or other release), in a release phase that refuses every participating access in
     * memory, so Host code run by that release can start or continue no operation, hostWork, proof, handback, scope,
     * stop or driver work (a nested invocation still counts as fresher). Returns the first Throwable that release
     * threw, never throws it. A frame that is not current or not idle keeps its references, still invalidated and held,
     * until a later release from idle or the frame's end; a phase already running keeps its right to complete and its
     * result.
     */
    public static function releaseInvalidated(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): ?\Throwable
    {
        $state = self::state($pdo);
        if ($state === null || $state->liveFrame() !== $frame || ! self::owns($state, $frame) || ! self::idle($state)) {
            return null;
        }
        $state->releasing = true;
        try {
            return $frame->release(false, true);
        } finally {
            $state->releasing = false;
        }
    }

    /**
     * Grants the one sequential child (operation) lease under the current owning frame of this owner: a root callback,
     * its subordinate resource scope or a Basic resource scope, while that frame still owns its exact lease. Refused,
     * touching nothing, when there is no such frame, a child, hostWork, cleanup or boundary proof is pending, or a stop
     * or retirement is recorded. The lease is bound to that exact frame as its latest operation.
     *
     * The attempt passes the frame and the freshness number its {@see self::beginOperation()} returned: the operation
     * can then become eligible only as exactly that invocation of exactly that frame. An invocation whose current frame
     * is no longer the one it began in (another frame, or none) is refused: it never binds itself to another frame or
     * lease. Without them, a direct internal caller binds the lease to the frame's current freshness.
     */
    public static function acquireChildLease(
        #[SensitiveParameter]
        PDO $pdo,
        MatchedMutationOwnerRegistration $registration,
        ?MatchedMutationResourceFrame $begun = null,
        ?int $invocation = null,
    ): TransactionConnectionLease {
        $state = self::state($pdo);
        $frame = $state?->liveFrame();
        if ($state === null || $state->liveRegistration() !== $registration || $registration->hasLostAuthority()
            || ! self::parentOpen($state) || $state->lease === null || $state->retired || $state->stopped || ! self::idle($state)
            || ($frame !== null && ! self::owns($state, $frame)) || ($invocation !== null && $begun !== $frame)
        ) {
            throw new InvalidTransactionConfigurationException('The connection has no current root transaction or resource scope of this owner that can take a child.');
        }
        $state->child = new TransactionConnectionLease();
        if ($frame !== null) {
            $frame->invalidateCandidate();
            $frame->operation = $state->child;
            $frame->operationInvocation = $invocation ?? $frame->invocations;
        }

        return $state->child;
    }

    /**
     * In memory only: this exact child lease is current, bound to the current owning frame that still owns its lease,
     * nothing else is pending and the connection is cleared.
     */
    public static function isChildLeaseCurrent(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->retired || $state->stopped || $state->lease === null || $state->child !== $lease
            || $state->hostWork || $state->cleanupOnly || $state->proof || ! self::parentOpen($state)
        ) {
            return false;
        }
        $frame = $state->liveFrame();

        return $frame === null || (self::owns($state, $frame) && $frame->operation === $lease);
    }

    /**
     * Memory only, from the child's own authentic terminal handoff after its lease was settled: when this exact lease is
     * the latest operation of the current frame and no fresh invocation of this owner was seen since it took its lease,
     * its exact first Throwable becomes that frame's one-use cleanup candidate if its usable handback was proven, and
     * any other end (success, an unusable or unproven end, a later fresh invocation) clears it. A stale lease, another
     * frame or another owner changes nothing.
     */
    public static function offerCandidate(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease, ?\Throwable $first): void
    {
        $frame = self::state($pdo)?->liveFrame();
        if ($frame !== null && $frame->operation === $lease) {
            $frame->operation = null;
            // Only the latest invocation of this frame may become eligible: a fresh invocation since this operation took
            // its lease (refused or not) keeps the candidate cleared.
            $frame->invalidateCandidate();
            $frame->candidate = $frame->operationInvocation === $frame->invocations ? $first : null;
        }
    }

    /** The innermost owning frame of this live owner while its work phase runs, or null. Memory only. */
    public static function currentFrame(#[SensitiveParameter] PDO $pdo, MatchedMutationOwnerRegistration $registration): ?MatchedMutationResourceFrame
    {
        $state = self::state($pdo);

        return $state !== null && $state->lease !== null && $state->liveRegistration() === $registration ? $state->liveFrame() : null;
    }

    /**
     * Memory-only work-phase gate of exactly this owning frame: it is the current frame, it still owns its exact lease
     * (and parent), nothing is stopped or retired, and no child, hostWork, cleanup or boundary proof is pending. It
     * decides whether a hostWork, a cleanup or the frame's own boundary proof may begin. Normal issuance and read-only
     * observation never open it.
     */
    public static function isFrameGateOpen(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): bool
    {
        $state = self::state($pdo);

        return $state !== null && $state->liveFrame() === $frame && self::owns($state, $frame) && self::idle($state);
    }

    /**
     * Memory-only gate of exactly this frame's own boundary proof (Basic scope admission, hostWork boundary, scope
     * handback): the frame is current, owns its exact lease, its proof phase is open and nothing else is pending. Every
     * driver call of that proof passes it, the last one included.
     */
    public static function isProofGateOpen(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): bool
    {
        $state = self::state($pdo);

        return $state !== null && $state->proof && $state->liveFrame() === $frame && self::owns($state, $frame)
            && $state->child === null && ! $state->hostWork && ! $state->cleanupOnly && ! $state->releasing;
    }

    /**
     * Makes this frame the current owning frame of its own lease. Returns whether that exact transition happened. A Basic
     * scope opens with no current frame, in its admission proof phase; a subordinate scope only under its own current
     * root frame, directly in its work phase.
     */
    public static function openFrame(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame, bool $proof = false): bool
    {
        $state = self::state($pdo);
        if ($state === null || ! self::owns($state, $frame) || ! self::idle($state) || $state->liveFrame() !== ($frame->subordinate ? $frame->parent : null)) {
            return false;
        }
        $state->frame = WeakReference::create($frame);
        $state->proof = $proof;

        return true;
    }

    /** Leaves exactly this frame's admission proof phase into its work phase. Returns whether that transition happened. */
    public static function beginWork(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): bool
    {
        $state = self::state($pdo);
        if ($state === null || ! self::isProofGateOpen($pdo, $frame)) {
            return false;
        }
        $state->proof = false;

        return true;
    }

    /**
     * Enters exactly this frame's handback proof phase from its idle work phase. Returns whether it opened; a pending
     * child, hostWork, cleanup or proof, a stop, a retirement or a lost lease keeps it closed.
     */
    public static function enterProof(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): bool
    {
        $state = self::state($pdo);
        if ($state === null || ! self::isFrameGateOpen($pdo, $frame)) {
            return false;
        }
        $state->proof = true;

        return true;
    }

    /** Ends exactly this frame's boundary proof phase after a proven hostWork boundary. Returns whether that happened. */
    public static function leaveProof(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): bool
    {
        $state = self::state($pdo);
        if ($state === null || ! self::isProofGateOpen($pdo, $frame)) {
            return false;
        }
        $state->proof = false;

        return true;
    }

    /**
     * Hands exactly this frame's own lease back after its proven handback, from its proof phase only: a subordinate
     * scope releases its scope lease and restores its root frame, a Basic scope releases the owner's lease. Returns
     * whether that exact transition happened; nothing of another participant is touched.
     */
    public static function handBackFrame(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): bool
    {
        $state = self::state($pdo);
        if ($state === null || ! self::isProofGateOpen($pdo, $frame)) {
            return false;
        }
        if ($frame->subordinate) {
            $state->scope = null;
            $state->proof = false;
            $state->frame = $frame->parent === null ? null : WeakReference::create($frame->parent);

            return true;
        }
        $state->lease = null;
        $state->clearPhases();
        self::prune($pdo, $state);

        return true;
    }

    /**
     * Fence path only, memory only: ends this frame's current-frame status and restores its parent (a root frame). It
     * never clears a pending child, hostWork, cleanup or proof: unfinished work keeps every gate closed.
     */
    public static function closeFrame(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): void
    {
        $state = self::state($pdo);
        if ($state !== null && $state->liveFrame() === $frame) {
            $state->frame = $frame->parent === null ? null : WeakReference::create($frame->parent);
        }
    }

    /**
     * Grants the one subordinate resource scope lease inside exactly this current root frame, sharing the root's lease.
     * Refused, touching nothing, when the frame is not the current non-subordinate root frame or anything is pending.
     */
    public static function acquireScopeLease(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $root): ?TransactionConnectionLease
    {
        $state = self::state($pdo);
        if ($state === null || $root->subordinate || ! $root->joinsHost || ! self::isFrameGateOpen($pdo, $root)) {
            return null;
        }
        $root->invalidateCandidate();
        $state->scope = new TransactionConnectionLease();

        return $state->scope;
    }

    /** Retires the connection on behalf of exactly this subordinate scope lease. Returns whether that exact transition happened. */
    public static function retireScopeLease(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->scope !== $lease) {
            return false;
        }
        $state->scope = null;
        $state->retired = true;

        return true;
    }

    /** Opens the hostWork phase of exactly this current frame. Returns whether it opened; the frame gate must be open. */
    public static function enterHostWork(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): bool
    {
        $state = self::state($pdo);
        if ($state === null || ! self::isFrameGateOpen($pdo, $frame)) {
            return false;
        }
        $frame->invalidateCandidate();
        $state->hostWork = true;

        return true;
    }

    /**
     * Ends exactly this frame's hostWork after its callback threw: the callback did return control, so its phase is
     * over; the caller stops the resource. A callback that never returned (an abandoned Fiber) never reaches this, and
     * its phase stays pending. Touches nothing else.
     */
    public static function failHostWork(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): void
    {
        $state = self::state($pdo);
        if ($state !== null && $state->hostWork && $state->liveFrame() === $frame) {
            $state->hostWork = false;
        }
    }

    /**
     * Ends exactly this frame's boundary proof phase after that proof itself completed by throwing (a driver Throwable, a
     * false return, a detected mismatch or a lost gate): the proof did return control, so it is no longer pending. The
     * caller has already recorded the sticky stop; this grants no clearance and touches nothing else. A proof that never
     * returned (a suspended or abandoned Fiber) never reaches this, and its phase stays pending.
     */
    public static function failProof(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): void
    {
        $state = self::state($pdo);
        if ($state !== null && $state->proof && ! $state->hostWork && ! $state->cleanupOnly && $state->child === null
            && $state->liveFrame() === $frame && ($state->stopped || $state->retired)
        ) {
            $state->proof = false;
        }
    }

    /**
     * Moves exactly this frame from its returned hostWork into its boundary proof phase in one memory step, so no other
     * participating access can start between the callback's return and the proof. Returns whether that happened.
     */
    public static function finishHostWork(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): bool
    {
        $state = self::state($pdo);
        if ($state === null || ! $state->hostWork || $state->proof || $state->cleanupOnly || $state->child !== null
            || $state->releasing || $state->liveFrame() !== $frame || ! self::owns($state, $frame)
        ) {
            return false;
        }
        $state->hostWork = false;
        $state->proof = true;

        return true;
    }

    /**
     * Atomically consumes this frame's current cleanup candidate, if it is exactly this Throwable and the frame's
     * authority is current and usable, and enters CleanupOnly. Returns whether the window opened. Memory only.
     */
    public static function enterCleanup(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame, \Throwable $first): bool
    {
        $state = self::state($pdo);
        $eligible = $state !== null && ! $frame->cleanupUsed && $frame->candidate !== null && $frame->candidate === $first
            && self::isFrameGateOpen($pdo, $frame);
        $frame->invalidateCandidate();
        if (! $eligible) {
            return false;
        }
        $frame->cleanupUsed = true;
        $state->cleanupOnly = true;

        return true;
    }

    /** Ends the CleanupOnly window of exactly this frame, while it is the current frame; touches nothing else. */
    public static function leaveCleanup(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): void
    {
        $state = self::state($pdo);
        if ($state !== null && $state->liveFrame() === $frame) {
            $state->cleanupOnly = false;
        }
    }

    /** In memory only: whether a child, hostWork, cleanup or boundary proof of this connection is pending. */
    public static function isPhaseBusy(#[SensitiveParameter] PDO $pdo): bool
    {
        $state = self::state($pdo);

        return $state !== null && ! self::idle($state);
    }

    /** In memory only: whether a retirement is recorded for this connection object. */
    public static function isRetired(#[SensitiveParameter] PDO $pdo): bool
    {
        return self::state($pdo)?->retired === true;
    }

    /** A root callback, a subordinate scope or a Basic scope is the innermost working phase. */
    private static function parentOpen(TransactionConnectionClaimState $state): bool
    {
        return $state->liveFrame() !== null || ($state->rootCallback && $state->scope === null);
    }

    /** Nothing is pending: no child, hostWork, cleanup or boundary proof. */
    private static function idle(TransactionConnectionClaimState $state): bool
    {
        return $state->child === null && ! $state->hostWork && ! $state->cleanupOnly && ! $state->proof && ! $state->releasing;
    }

    /**
     * Whether this frame still owns its exact authority on this record: cleared (not retired or stopped), and its own
     * lease (and, for a subordinate scope, its root's lease) is the one held, in the phase it belongs to.
     */
    private static function owns(TransactionConnectionClaimState $state, MatchedMutationResourceFrame $frame): bool
    {
        if ($state->retired || $state->stopped || $state->lease === null) {
            return false;
        }
        if ($frame->subordinate) {
            return $frame->parent !== null && $state->lease === $frame->parent->lease && $state->scope === $frame->lease && $state->rootCallback;
        }

        return $state->lease === $frame->lease && $state->scope === null && $state->rootCallback === $frame->joinsHost;
    }

    /** Releases exactly this child lease and never the root. Returns whether that exact transition happened. */
    public static function releaseChildLease(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->retired || $state->child !== $lease) {
            return false;
        }
        $state->child = null;

        return true;
    }

    /** Retires the connection on behalf of exactly this child lease. Returns whether that exact transition happened. */
    public static function retireChildLease(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->child !== $lease) {
            return false;
        }
        $state->child = null;
        $state->retired = true;

        return true;
    }

    /** Keeps the first stop cause weakly: it never replaces an earlier one that is still alive. */
    public static function noteStopCause(#[SensitiveParameter] PDO $pdo, \Throwable $cause): void
    {
        $state = self::state($pdo);
        if ($state !== null && $state->stopCause?->get() === null) {
            $state->stopCause = WeakReference::create($cause);
        }
    }

    /** The recorded stop cause if it is still alive, else null. */
    public static function stopCause(#[SensitiveParameter] PDO $pdo): ?\Throwable
    {
        return self::state($pdo)?->stopCause?->get();
    }

    /** Whether this owner retired its connection. An opaque legacy claim is a conflict, not a retirement. */
    public static function isRetiredBy(#[SensitiveParameter] PDO $pdo, MatchedMutationOwnerRegistration $registration): bool
    {
        $state = self::state($pdo);

        return $state !== null && $state->retired && $state->liveRegistration() === $registration;
    }

    private static function state(#[SensitiveParameter] PDO $pdo): ?TransactionConnectionClaimState
    {
        return self::$claims !== null && isset(self::$claims[$pdo]) ? self::$claims[$pdo] : null;
    }

    private static function store(#[SensitiveParameter] PDO $pdo, TransactionConnectionClaimState $state): void
    {
        self::$claims ??= new WeakMap();
        self::$claims[$pdo] = $state;
    }

    private static function prune(#[SensitiveParameter] PDO $pdo, TransactionConnectionClaimState $state): void
    {
        if ($state->isEmpty() && self::$claims !== null) {
            unset(self::$claims[$pdo]);
        }
    }
}
