<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Throwable;

/**
 * The private record of one owning composition scope of a {@see PdoMatchedMutationOwner}: a Basic resource scope, a
 * bound root's callback, or one subordinate resource scope inside that callback. It is the parent relation of a
 * sequential operation lease, kept separate from transaction ownership: a Basic scope's operations are Owned, a root's
 * (and its subordinate scope's) operations join the root transaction.
 *
 * It is held strongly only by the call frame of the scope or root that created it, and referred to weakly by the
 * single claim record of {@see TransactionConnectionClaim} while its work phase runs. It holds no PDO, owner,
 * registration or attempt, so no strong path from the weak registry reaches the connection or an owner. The exact
 * Throwables it keeps live only as long as that call frame.
 *
 * Letting go of a retained Throwable can run Host code (its destruction, or that of an object it owns), and that code
 * may throw or reenter the owner. No authority transition therefore drops one: {@see self::invalidateCandidate()} only
 * moves an invalidated candidate aside, and {@see self::release()} lets go of them at a point where the transition is
 * complete, under the caller's exception precedence: when a fresh operation starts (inside its own protected
 * invocation) and when the frame ends (after its handback or fence).
 *
 * @internal
 */
final class MatchedMutationResourceFrame
{
    /**
     * The exact first Throwable of the latest operation of this frame whose authentic handback proved a usable
     * resource (IdleConfirmed for Basic, HostActiveConfirmed inside a root). One-use: any later work, operation,
     * scope exit or authority loss clears it. It is the only source of a cleanup eligibility.
     */
    public ?Throwable $candidate = null;

    /**
     * The child lease of this frame's latest operation while it runs, until its own terminal handoff offers or clears the
     * candidate. Binds that operation, its gate and its candidate to this exact frame.
     */
    public ?TransactionConnectionLease $operation = null;

    /**
     * Eligibility freshness, kept apart from the operation's lease and gate identity: the number of fresh first invocations
     * of this owner's attempts seen while this frame was current, and the value it had when the current operation took
     * its lease. A later fresh invocation, even one refused while that operation is still pending, makes them differ, so
     * the earlier operation's own handoff can no longer offer a candidate; its lease, gate and result are untouched.
     */
    public int $invocations = 0;

    public int $operationInvocation = -1;

    /** Whether this frame's one cleanup window was already consumed. */
    public bool $cleanupUsed = false;

    /** The exact primary reported for a composite stop of this frame, or the exact Throwable that stopped it. */
    public ?Throwable $stopFirst = null;

    /** A failure of the cleanup closure. Secondary only: never thrown, published or put before the primary. */
    public ?Throwable $secondary = null;

    /**
     * Invalidated candidates, retained only until the next controlled release of this frame. Never a candidate.
     *
     * @var list<Throwable>
     */
    private array $invalidated = [];

    /**
     * The verified session snapshot of this resource, from its qualified admission (Basic scope or root). A subordinate
     * scope shares its root's snapshot. Boundary proofs compare against it; they never accept a fresh unrelated session.
     *
     * @var array{id: string, autocommit: int, version: string, sqlMode: string, foreignKeys: int, uniqueChecks: int, isolation: string, readOnly: int}|null
     */
    public ?array $session = null;

    /**
     * @param bool $joinsHost True inside a root transaction (root callback or its subordinate scope): its operations
     *     are JoinHost children and its resource is expected active. False for a Basic scope: Owned, expected idle.
     * @param bool $subordinate True for a resource scope inside a root callback; it shares the root's lease.
     * @param TransactionConnectionLease $lease The top-level lease of a Basic scope or root, or the scope lease of a
     *     subordinate scope.
     * @param MatchedMutationResourceFrame|null $parent The root frame of a subordinate scope.
     */
    public function __construct(
        public readonly bool $joinsHost,
        public readonly bool $subordinate,
        public readonly TransactionConnectionLease $lease,
        public readonly ?MatchedMutationResourceFrame $parent = null,
    ) {}

    /** Invalidates the current candidate without letting go of it, so no Host code runs inside a transition. */
    public function invalidateCandidate(): void
    {
        if ($this->candidate !== null) {
            $this->invalidated[] = $this->candidate;
            $this->candidate = null;
        }
    }

    /**
     * Lets go of the Host Throwables this frame retains, one reference at a time: the invalidated candidates, and with
     * $all (the frame has ended) also its candidate, secondary and stop cause. A Throwable thrown by such a release
     * never stops the others. With $keepFirst the first of them is returned for the caller to throw; every other one is
     * let go the same way and discarded, so this method never throws.
     */
    public function release(bool $all, bool $keepFirst): ?Throwable
    {
        $kept = null;
        while (true) {
            try {
                if ($this->invalidated !== []) {
                    array_pop($this->invalidated);
                } elseif ($all && $this->candidate !== null) {
                    $this->candidate = null;
                } elseif ($all && $this->secondary !== null) {
                    $this->secondary = null;
                } elseif ($all && $this->stopFirst !== null) {
                    $this->stopFirst = null;
                } else {
                    return $kept;
                }
            } catch (Throwable $thrown) {
                if ($keepFirst && $kept === null) {
                    $kept = $thrown;
                } else {
                    // Let go of it the same controlled way on the next pass.
                    $this->invalidated[] = $thrown;
                }
                unset($thrown);
            }
        }
    }
}
