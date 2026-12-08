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
     * Root gate, memory only: this exact lease is current and cleared, no child is pending and the root is not inside
     * its callback phase. The root performs driver I/O only while this is true.
     */
    public static function isRootGateOpen(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): bool
    {
        $state = self::state($pdo);

        return $state !== null && ! $state->retired && ! $state->stopped && $state->lease === $lease && $state->child === null && ! $state->rootCallback
            && $state->scope === null && ! $state->hostWork && ! $state->cleanupOnly;
    }

    /**
     * Opens the callback phase for exactly this current root lease. Returns whether it opened. The optional frame becomes
     * the current owning frame of the callback, the parent of its children, resource scope and hostWork.
     */
    public static function enterRootCallback(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease, ?MatchedMutationResourceFrame $frame = null): bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->retired || $state->stopped || $state->lease !== $lease || $state->child !== null || $state->rootCallback
            || $state->scope !== null || $state->hostWork || $state->cleanupOnly || $state->liveFrame() !== null
        ) {
            return false;
        }
        $state->rootCallback = true;
        $state->frame = $frame === null ? null : WeakReference::create($frame);

        return true;
    }

    /** Ends the callback phase of exactly this root lease; touches nothing else. A pending subordinate scope stays and keeps the root gate closed. */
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
     * Grants the one sequential child (operation) lease under the current owning frame of this owner: a root callback,
     * its subordinate resource scope or a Basic resource scope. Refused, touching nothing, when there is no such frame,
     * a child, hostWork or cleanup is pending, or a stop or retirement is recorded. A later operation invalidates the
     * frame's earlier cleanup candidate.
     */
    public static function acquireChildLease(#[SensitiveParameter] PDO $pdo, MatchedMutationOwnerRegistration $registration): TransactionConnectionLease
    {
        $state = self::state($pdo);
        if ($state === null || $state->liveRegistration() !== $registration || $registration->hasLostAuthority()
            || ! self::parentOpen($state) || $state->lease === null || $state->child !== null || $state->retired || $state->stopped
            || $state->hostWork || $state->cleanupOnly
        ) {
            throw new InvalidTransactionConfigurationException('The connection has no current root transaction or resource scope of this owner that can take a child.');
        }
        $frame = $state->liveFrame();
        if ($frame !== null) {
            $frame->candidate = null;
        }
        $state->child = new TransactionConnectionLease();

        return $state->child;
    }

    /** In memory only: this exact child lease is current under a current owning frame and the connection is cleared. */
    public static function isChildLeaseCurrent(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): bool
    {
        $state = self::state($pdo);

        return $state !== null && ! $state->retired && ! $state->stopped && $state->lease !== null && self::parentOpen($state)
            && ! $state->hostWork && ! $state->cleanupOnly && $state->child === $lease;
    }

    /**
     * Memory only, from the child's own authentic terminal handoff: the exact first Throwable of an operation whose
     * usable handback was proven becomes the current frame's one-use cleanup candidate; any other end (success, an
     * unusable or unproven end) clears it. Nothing else is touched.
     */
    public static function offerCandidate(#[SensitiveParameter] PDO $pdo, ?\Throwable $first): void
    {
        $frame = self::state($pdo)?->liveFrame();
        if ($frame !== null) {
            $frame->candidate = $first;
        }
    }

    /** The innermost owning frame of this live owner while its work phase runs, or null. Memory only. */
    public static function currentFrame(#[SensitiveParameter] PDO $pdo, MatchedMutationOwnerRegistration $registration): ?MatchedMutationResourceFrame
    {
        $state = self::state($pdo);

        return $state !== null && $state->lease !== null && $state->liveRegistration() === $registration ? $state->liveFrame() : null;
    }

    /**
     * Memory-only gate of an owning frame's own boundary I/O (Basic scope admission and handback proofs, hostWork
     * boundary proofs): its exact lease is current, nothing is stopped or retired, and no child, hostWork, cleanup or
     * other subordinate scope is pending. Normal issuance and read-only observation never open it.
     */
    public static function isFrameGateOpen(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->retired || $state->stopped || $state->child !== null || $state->hostWork || $state->cleanupOnly || $state->lease === null) {
            return false;
        }

        return $frame->subordinate
            ? $state->scope === $frame->lease && $state->rootCallback
            : $state->lease === $frame->lease && $state->scope === null;
    }

    /** Makes this frame the current owning frame of its own lease. Returns whether that exact transition happened. */
    public static function openFrame(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->retired || $state->stopped || $state->child !== null || $state->hostWork || $state->cleanupOnly) {
            return false;
        }
        $owns = $frame->subordinate ? $state->scope === $frame->lease && $state->rootCallback : $state->lease === $frame->lease && $state->scope === null && ! $state->rootCallback;
        // A Basic scope opens with no current frame; a subordinate scope only under its own current root frame.
        if (! $owns || $state->liveFrame() !== ($frame->subordinate ? $frame->parent : null)) {
            return false;
        }
        $state->frame = WeakReference::create($frame);

        return true;
    }

    /** Ends this frame's work phase and restores its parent (a root frame) as the current frame; touches nothing else. */
    public static function closeFrame(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): void
    {
        $state = self::state($pdo);
        if ($state !== null && $state->liveFrame() === $frame) {
            $state->frame = $frame->parent === null ? null : WeakReference::create($frame->parent);
            $state->hostWork = false;
            $state->cleanupOnly = false;
        }
    }

    /**
     * Grants the one subordinate resource scope lease inside exactly this current root frame, sharing the root's lease.
     * Refused, touching nothing, when the frame is not the current non-subordinate root frame or anything is pending.
     */
    public static function acquireScopeLease(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $root): ?TransactionConnectionLease
    {
        $state = self::state($pdo);
        if ($state === null || $state->retired || $state->stopped || ! $state->rootCallback || $state->lease !== $root->lease
            || $root->subordinate || ! $root->joinsHost || $state->liveFrame() !== $root
            || $state->scope !== null || $state->child !== null || $state->hostWork || $state->cleanupOnly
        ) {
            return null;
        }
        $root->candidate = null;
        $state->scope = new TransactionConnectionLease();

        return $state->scope;
    }

    /** Releases exactly this subordinate scope lease, never the root. Returns whether that exact transition happened. */
    public static function releaseScopeLease(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->retired || $state->scope !== $lease) {
            return false;
        }
        $state->scope = null;

        return true;
    }

    /** Retires the connection on behalf of exactly this subordinate scope lease. Returns whether that exact transition happened. */
    public static function retireScopeLease(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->scope !== $lease) {
            return false;
        }
        $state->scope = null;
        $state->child = null;
        $state->retired = true;

        return true;
    }

    /** Opens the hostWork phase of exactly this current frame. Returns whether it opened; the frame gate must be open. */
    public static function enterHostWork(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->liveFrame() !== $frame || ! self::isFrameGateOpen($pdo, $frame)) {
            return false;
        }
        $frame->candidate = null;
        $state->hostWork = true;

        return true;
    }

    /** Ends the hostWork phase of exactly this frame; touches nothing else. */
    public static function leaveHostWork(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): void
    {
        $state = self::state($pdo);
        if ($state !== null && $state->liveFrame() === $frame) {
            $state->hostWork = false;
        }
    }

    /**
     * Atomically consumes this frame's current cleanup candidate, if it is exactly this Throwable and the frame's
     * authority is current and usable, and enters CleanupOnly. Returns whether the window opened. Memory only.
     */
    public static function enterCleanup(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame, \Throwable $first): bool
    {
        $state = self::state($pdo);
        $eligible = $state !== null && $state->liveFrame() === $frame && ! $frame->cleanupUsed
            && $frame->candidate !== null && $frame->candidate === $first && self::isFrameGateOpen($pdo, $frame);
        $frame->candidate = null;
        if (! $eligible) {
            return false;
        }
        $frame->cleanupUsed = true;
        $state->cleanupOnly = true;

        return true;
    }

    /** Ends the CleanupOnly window of exactly this frame; touches nothing else. */
    public static function leaveCleanup(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame): void
    {
        $state = self::state($pdo);
        if ($state !== null && $state->liveFrame() === $frame) {
            $state->cleanupOnly = false;
        }
    }

    /** In memory only: whether the CleanupOnly window or a hostWork of this connection is running. */
    public static function isPhaseBusy(#[SensitiveParameter] PDO $pdo): bool
    {
        $state = self::state($pdo);

        return $state !== null && ($state->cleanupOnly || $state->hostWork || $state->child !== null);
    }

    /** A root callback, a subordinate scope or a Basic scope is the innermost working phase. */
    private static function parentOpen(TransactionConnectionClaimState $state): bool
    {
        return $state->liveFrame() !== null || ($state->rootCallback && $state->scope === null);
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
