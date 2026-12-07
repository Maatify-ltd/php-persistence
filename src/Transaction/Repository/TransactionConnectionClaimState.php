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

    /** The one sequential child lease inside a root callback. It never outlives the root lease. */
    public ?TransactionConnectionLease $child = null;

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

    public function isEmpty(): bool
    {
        return ! $this->blocks() && $this->liveRegistration() === null;
    }
}
