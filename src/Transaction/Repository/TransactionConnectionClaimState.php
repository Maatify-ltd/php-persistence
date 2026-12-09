<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use WeakReference;

/**
 * Per-connection authority record kept by {@see TransactionConnectionClaim}. Registration, the active
 * lease, sticky retirement and the sticky stop are separate facts; the retirement and the stop last as
 * long as the connection object lives. It holds no strong reference to the connection, the
 * owner registration or any attempt.
 *
 * @internal
 */
final class TransactionConnectionClaimState
{
    /** An opaque Protected, Verified or unbound matched claim, exactly the published meaning. */
    public bool $legacy = false;

    /** @var WeakReference<MatchedMutationOwnerRegistration>|null */
    public ?WeakReference $registration = null;

    public ?TransactionConnectionLease $lease = null;

    /** Sticky while the connection object lives. */
    public bool $retired = false;

    /**
     * Sticky restriction recorded when an operation lost its authority before an authentic handoff. It is
     * separate from lease ownership: it forbids new registrations and leases while the connection object lives,
     * and never releases, retires or overwrites a lease that belongs to someone else.
     */
    public bool $stopped = false;

    /**
     * Bound root transaction only: the root holds {@see self::$lease} across its callback. While true, an authentic
     * same-owner child may take {@see self::$child}; the root itself performs no driver I/O.
     */
    public bool $rootCallback = false;

    /**
     * The one sequential operation (child) lease under the current owning frame: a root callback, its subordinate
     * resource scope or a Basic resource scope. It never outlives the parent's lease, and it says nothing about who
     * owns the transaction: that belongs to the frame.
     */
    public ?TransactionConnectionLease $child = null;

    /** The one subordinate resource scope lease inside the current root callback. It never outlives the root lease. */
    public ?TransactionConnectionLease $scope = null;

    /**
     * Weak: the innermost owning frame whose work phase is running (root callback, subordinate scope or Basic scope).
     * Null outside any such phase. Weak so the registry never keeps a frame, or a Throwable it holds, alive.
     *
     * @var WeakReference<MatchedMutationResourceFrame>|null
     */
    public ?WeakReference $frame = null;

    /** A trusted hostWork callback of the current frame is running: no other participating access may start. */
    public bool $hostWork = false;

    /** The one bounded CleanupOnly window of a composite stop is running: every participating access is refused. */
    public bool $cleanupOnly = false;

    /**
     * The current frame's own boundary proof is running (Basic scope admission, hostWork boundary or scope handback):
     * only that frame's proof may reach the driver; every other participating access is refused until it ends.
     */
    public bool $proof = false;

    /**
     * A fresh attempt is letting go of its current frame's invalidated references, which can run Host code: every
     * participating access is refused until that release ends.
     */
    public bool $releasing = false;

    /**
     * Weak, memory-only: the exact first Throwable of a child that stopped or retired the connection, so a root whose
     * callback swallowed it can name it again. Weak so the registry never keeps a Throwable or its trace alive.
     *
     * @var WeakReference<\Throwable>|null
     */
    public ?WeakReference $stopCause = null;

    /** Whether any claim, active lease, retirement or stop forbids a new participant. Registration alone never does. */
    public function blocks(): bool
    {
        return $this->legacy || $this->lease !== null || $this->retired || $this->stopped;
    }

    public function liveRegistration(): ?MatchedMutationOwnerRegistration
    {
        return $this->registration?->get();
    }

    public function liveFrame(): ?MatchedMutationResourceFrame
    {
        return $this->frame?->get();
    }

    /** Clears every phase and subordinate fact of a lease that is being handed back or retired. */
    public function clearPhases(): void
    {
        $this->child = null;
        $this->scope = null;
        $this->frame = null;
        $this->rootCallback = false;
        $this->hostWork = false;
        $this->cleanupOnly = false;
        $this->proof = false;
    }

    public function isEmpty(): bool
    {
        return ! $this->blocks() && $this->liveRegistration() === null;
    }
}
