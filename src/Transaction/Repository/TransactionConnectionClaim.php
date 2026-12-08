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
        $state->child = null;
        $state->rootCallback = false;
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
        $state->child = null;
        $state->rootCallback = false;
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

        return $state !== null && ! $state->retired && ! $state->stopped && $state->lease === $lease && $state->child === null && ! $state->rootCallback;
    }

    /** Opens the callback phase for exactly this current root lease. Returns whether it opened. */
    public static function enterRootCallback(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): bool
    {
        $state = self::state($pdo);
        if ($state === null || $state->retired || $state->stopped || $state->lease !== $lease || $state->child !== null || $state->rootCallback) {
            return false;
        }
        $state->rootCallback = true;

        return true;
    }

    /** Ends the callback phase of exactly this root lease; touches nothing else. */
    public static function leaveRootCallback(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): void
    {
        $state = self::state($pdo);
        if ($state !== null && $state->lease === $lease) {
            $state->rootCallback = false;
        }
    }

    /** In memory only: whether this live owner's root is inside its callback phase on this connection. */
    public static function isRootCallbackActive(#[SensitiveParameter] PDO $pdo, MatchedMutationOwnerRegistration $registration): bool
    {
        $state = self::state($pdo);

        return $state !== null && $state->rootCallback && $state->lease !== null && $state->liveRegistration() === $registration;
    }

    /**
     * Grants the one sequential child lease inside the current root callback of this owner. Refused, touching
     * nothing, when there is no such root, a child is pending, or a stop or retirement is recorded.
     */
    public static function acquireChildLease(#[SensitiveParameter] PDO $pdo, MatchedMutationOwnerRegistration $registration): TransactionConnectionLease
    {
        $state = self::state($pdo);
        if ($state === null || $state->liveRegistration() !== $registration || $registration->hasLostAuthority()
            || ! $state->rootCallback || $state->lease === null || $state->child !== null || $state->retired || $state->stopped
        ) {
            throw new InvalidTransactionConfigurationException('The connection has no current root transaction of this owner that can take a child.');
        }
        $state->child = new TransactionConnectionLease();

        return $state->child;
    }

    /** In memory only: this exact child lease is current under a current root and the connection is cleared. */
    public static function isChildLeaseCurrent(#[SensitiveParameter] PDO $pdo, TransactionConnectionLease $lease): bool
    {
        $state = self::state($pdo);

        return $state !== null && ! $state->retired && ! $state->stopped && $state->lease !== null && $state->rootCallback && $state->child === $lease;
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
