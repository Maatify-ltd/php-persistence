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
 * Any unfinished call that still refers to it can hold it strongly, directly (the scope or root call that created it,
 * an attempt that began in it, a suspended cleanup or hostWork) or through a subordinate frame that names it as parent,
 * possibly after the creating call ended; the single claim record of {@see TransactionConnectionClaim} refers to it
 * only weakly while its work phase runs. Such a hold grants no authority: it restores no lease and opens no gate. It
 * holds no PDO, owner, registration or attempt, so no strong path from the weak registry reaches the connection or an
 * owner. Once it has ended it retains nothing new; what it still held is let go of by its final release, which may
 * itself still be running.
 *
 * Letting go of a retained Throwable can run Host code (its destruction, or that of an object it owns), and that code
 * may throw or reenter the owner. No authority transition therefore drops one: {@see self::invalidateCandidate()} only
 * moves an invalidated candidate aside, and {@see self::release()} lets go of them at a point where the transition is
 * complete, under the caller's exception precedence: when a fresh operation finds its frame idle (inside its own
 * protected invocation) and when the frame ends (after its handback or fence). Each reference is let go of from the
 * pending finally of the one before, so a Fiber abandoned inside one destruction still lets go of the rest.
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
     * Eligibility freshness, kept apart from the operation's lease and gate identity: the number of fresh first
     * invocations of this owner's attempts seen while this frame was current, and the number its current operation's
     * own invocation received when that invocation started (bound to its lease when it takes one). A later fresh
     * invocation, even one refused while that operation is still pending, makes them differ, so the earlier operation's
     * own handoff can no longer offer a candidate; its lease, gate and result are untouched.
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
     * Whether this frame has ended (handed back or fenced): set when its final release begins, after which it retains
     * nothing new. That release may still be running (or be interrupted and continue during an unwinding) after this
     * is set, so it does not mean that everything was let go of.
     */
    private bool $ended = false;

    /**
     * The first Throwable a running release keeps for its caller. Held on the frame, not in the release's own scope, so
     * a release interrupted by an abandoned Fiber leaves it here for a later controlled release.
     */
    private ?Throwable $kept = null;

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

    /** Whether this frame has ended: a late continuation must not retain anything on it. */
    public function hasEnded(): bool
    {
        return $this->ended;
    }

    /**
     * Takes over a cleanup's Throwable from the caller's variable (left null). It becomes the secondary only while this
     * frame still runs and has none; otherwise it is retained for the frame's end, or, when the frame has already ended
     * (a late continuation), let go of at once under control. It is never thrown.
     *
     * @param-out null $thrown
     */
    public function keepSecondary(?Throwable &$thrown): void
    {
        if ($thrown === null) {
            return;
        }
        if (! $this->ended && $this->secondary === null) {
            $this->secondary = $thrown;
            $thrown = null;

            return;
        }
        $this->invalidated[] = $thrown;
        $thrown = null;
        if ($this->ended) {
            $this->release(false, false);
        }
    }

    /**
     * Lets go of a value the library withholds (a payload or hostWork result it will not return) without letting a
     * Throwable of its destruction escape: such a Throwable is let go of the same way. Used on the paths that return
     * nothing: while another Throwable escapes, which keeps its precedence, or while an abandoned Fiber unwinds, which
     * it never interrupts.
     */
    public static function discard(mixed &$slot): void
    {
        while ($slot !== null) {
            try {
                self::letGoOnce($slot);
            } catch (Throwable $thrown) {
                $slot = $thrown;
                unset($thrown);
            }
        }
    }

    /**
     * Drops the caller's one reference. When it was the last one, PHP destroys the value right here, and a Throwable of
     * that destruction (Host code) leaves this call; the slot is already null then.
     *
     * @param-out null $slot
     */
    private static function letGoOnce(mixed &$slot): void
    {
        $slot = null;
    }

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
        if ($all) {
            // Ended: nothing new is retained from here on; the drain below may still be running.
            $this->ended = true;
        }
        $this->drain($all, $keepFirst);
        if (! $keepFirst) {
            return null;
        }
        $kept = $this->kept;
        $this->kept = null;

        return $kept;
    }

    /**
     * Lets go of one held reference, then of the rest from a finally block: when Host code run by a destruction
     * suspends a Fiber that is then abandoned, the unwinding still runs that pending finally, so every later reference
     * is let go of the same controlled way (a suspension during that unwinding cannot happen again).
     */
    private function drain(bool $all, bool $keepFirst): void
    {
        $more = false;
        try {
            $more = $this->invalidated !== [] || (! $keepFirst && $this->kept !== null)
                || ($all && ($this->candidate !== null || $this->secondary !== null || $this->stopFirst !== null));
            if (! $more) {
                return;
            }
            if ($this->invalidated !== []) {
                array_pop($this->invalidated);
            } elseif (! $keepFirst && $this->kept !== null) {
                $this->kept = null;
            } elseif ($this->candidate !== null) {
                $this->candidate = null;
            } elseif ($this->secondary !== null) {
                $this->secondary = null;
            } else {
                $this->stopFirst = null;
            }
        } catch (Throwable $thrown) {
            if ($keepFirst && $this->kept === null) {
                $this->kept = $thrown;
            } else {
                // Let go of it the same controlled way on a later pass.
                $this->invalidated[] = $thrown;
            }
            unset($thrown);
        } finally {
            if ($more) {
                $this->drain($all, $keepFirst);
            }
        }
    }

    /**
     * The controlled end of a frame that returns nothing (a failure, a fence, an escaping release Throwable or an
     * abandoned Fiber): lets go of everything it still retains, then of the withheld payload. The payload step is the
     * pending finally of the release, so a Fiber abandoned inside the release still lets go of the payload during its
     * unwinding; called from a finally block that is already running, it keeps every step reachable.
     */
    public function endWithheld(mixed &$payload): void
    {
        try {
            $this->release(true, false);
        } finally {
            self::discard($payload);
        }
    }
}
