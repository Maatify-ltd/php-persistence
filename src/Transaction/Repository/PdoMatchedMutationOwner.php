<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Closure;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use PDO;
use SensitiveParameter;
use Throwable;

/**
 * The logical authority for the bound matched identity mutations of one exact Host PDO object. Unreleased,
 * absent from 1.1.0.
 *
 * Configure one owner per connection in the Host's composition, then create a fresh
 * {@see PdoBoundMatchedMutationAttempt} for every operation:
 *
 *     $owner = PdoMatchedMutationOwner::strictIdentity($pdo);
 *     $attempt = $owner->newAttempt();
 *     $matched = $attempt->runByIdentity($pdo, $plan, $identity, $assignments);
 *
 * Registration is memory only. It sends no SQL, reads no attribute and changes no PDO or session setting,
 * and it does not move the connection's ownership away from the Host: the Host keeps the connection, its
 * serialized use and its disposal. Actual eligibility is decided by each attempt at invocation. A
 * registration is not an active delegation and grants no authority to send SQL.
 *
 * One live owner may be registered for an exact PDO object. A second registration, and a registration of a
 * connection that is claimed by another capability, leased or retired, are refused before any driver call.
 * An abandoned idle registration expires with its owner and its attempts. An active lease that was not
 * settled, a retirement and a sticky stop recorded for a lost authority stay in force while the PDO object
 * lives: destroying the owner, creating a new owner, unwinding or garbage collection never clears them.
 *
 * Existing unbound capabilities, {@see PdoSafeMatchedMutationAttempt} included, keep their published
 * contract and need no owner. The library cannot fence raw aliases of the same PDO; the Host keeps its
 * serialized-use and disposal obligations for them.
 *
 * Objects of this class are not cloneable: a clone is refused by the engine. Serialization and restoration
 * are refused with {@see TransactionLifecycleException}.
 */
final class PdoMatchedMutationOwner
{
    private ?MatchedMutationOwnerRegistration $registration = null;

    private function __construct() {}

    /**
     * Registers a strict-profile owner for this exact PDO object. Strict SQL is required at each invocation,
     * as for {@see PdoSafeMatchedMutationAttempt::runByIdentity()}.
     *
     * @param PDO $pdo The Host's connection. It is referred to weakly; the Host keeps ownership.
     *
     * @throws InvalidTransactionConfigurationException When the connection is already registered, claimed, leased or retired.
     */
    public static function strictIdentity(#[SensitiveParameter] PDO $pdo): self
    {
        return self::register($pdo, false);
    }

    /**
     * Registers an owner whose attempts opt into the guarded non-strict identity profile of
     * {@see PdoSafeMatchedMutationAttempt::withGuardedNonStrict()}: otherwise eligible non-strict sessions are
     * admitted and a matched UPDATE requires zero counted diagnostics. Registration changes no connection setting.
     *
     * @param PDO $pdo The Host's connection. It is referred to weakly; the Host keeps ownership.
     *
     * @throws InvalidTransactionConfigurationException When the connection is already registered, claimed, leased or retired.
     */
    public static function guardedNonStrictIdentity(#[SensitiveParameter] PDO $pdo): self
    {
        return self::register($pdo, true);
    }

    /**
     * Creates a fresh one-shot attempt bound to this owner and its PDO. The binding is immutable. Creating an
     * attempt performs no I/O and takes no lease.
     *
     * @throws TransactionLifecycleException When this object was not created by one of the factories.
     */
    public function newAttempt(): PdoBoundMatchedMutationAttempt
    {
        $issue = Closure::bind(
            static fn(MatchedMutationOwnerRegistration $registration): PdoBoundMatchedMutationAttempt => new PdoBoundMatchedMutationAttempt($registration),
            null,
            PdoBoundMatchedMutationAttempt::class,
        );

        return $issue($this->issued());
    }

    /**
     * Creates a fresh one-shot root transaction bound to this owner and its PDO, for several bound matched
     * mutations that must commit or roll back together. Creating it performs no I/O and takes no lease, and it
     * creates no public authority: see {@see PdoBoundMatchedMutationTransaction}.
     *
     * @throws TransactionLifecycleException When this object was not created by one of the factories.
     */
    public function newTransaction(): PdoBoundMatchedMutationTransaction
    {
        $issue = Closure::bind(
            static fn(MatchedMutationOwnerRegistration $registration, PdoMatchedMutationOwner $owner): PdoBoundMatchedMutationTransaction => new PdoBoundMatchedMutationTransaction($registration, $owner),
            null,
            PdoBoundMatchedMutationTransaction::class,
        );

        return $issue($this->issued(), $this);
    }

    /**
     * Read-only observation, never proof that the connection is usable or clear: true when this owner retired
     * its connection, when an operation of this owner lost its authority without an authentic handoff, when a
     * sticky stop is recorded for this connection object (whichever registration recorded it), or when the
     * connection no longer exists. False grants no clearance. An opaque claim of another capability is a
     * conflict, not an asserted retirement.
     *
     * @throws TransactionLifecycleException When this object was not created by one of the factories.
     */
    public function isStopped(): bool
    {
        $registration = $this->issued();
        $pdo = $registration->connection();

        return $pdo === null
            || $registration->hasLostAuthority()
            || TransactionConnectionClaim::isRetiredBy($pdo, $registration)
            || TransactionConnectionClaim::isStopped($pdo);
    }

    /**
     * Evidence about the first Throwable of one finished attempt of this owner, or null. Memory only: no I/O, no
     * probe, no cleanup, and it is a historical record, not a current permit or a last-error lookup. It remains
     * readable after later work, after the connection was retired or collected, and after the attempt's lease ended.
     *
     * It returns the evidence only for an authentic, completed first invocation of an attempt this owner issued,
     * and only for the exact first Throwable object that invocation recorded. A different, older, wrapped,
     * translated, repeated or foreign Throwable, an attempt of another owner, an attempt that was not issued by an
     * owner, a call before or during the run, and a normal return all give null. A first Throwable whose origin
     * was not proven yields Unattributed evidence without a site, never another operation's facts.
     *
     * The evidence is never authority: it grants no retry, reuse, recovery or cleanup right. The original Throwable
     * can contain raw driver text, SQL fragments or bound values in its message and trace; keep it away from
     * logs and responses unless the Host has reviewed that exposure.
     *
     * @param PdoBoundMatchedMutationAttempt $attempt An attempt of this owner.
     * @param Throwable $failure The exact Throwable the attempt's first invocation threw.
     *
     * @throws TransactionLifecycleException When this object was not created by one of the factories.
     */
    public function failureOf(PdoBoundMatchedMutationAttempt $attempt, Throwable $failure): ?MatchedMutationFailureEvidenceDTO
    {
        $registration = $this->issued();
        $read = Closure::bind(
            static fn(PdoBoundMatchedMutationAttempt $bound): array => [$bound->registration, $bound->terminal],
            null,
            PdoBoundMatchedMutationAttempt::class,
        );
        [$owner, $terminal] = $read($attempt);
        if ($owner !== $registration || ! $terminal instanceof MatchedMutationTerminalRecord || $terminal->first !== $failure) {
            return null;
        }

        return $terminal->evidence;
    }

    /**
     * Runs the callback once inside one resource scope of this owner and returns its payload unchanged. A scope is a
     * resource lease, never a transaction: it sends no START, COMMIT or ROLLBACK and opens no witness.
     *
     * Outside any scope or root of this owner it is a Basic composite scope. It takes the owner's exclusive lease in
     * memory, then proves, under that lease and before the callback, the same qualified idle resource as a bound root
     * (exact native class, mysql, non-persistent, default statement class, a supported error mode, stable idle
     * activity, autocommit, READ-COMMITTED or REPEATABLE-READ, read-write, foreign key and unique checks on, strict or
     * the owner's guarded non-strict profile). A bound matched attempt run inside it is a sequential operation under
     * the scope's lease and is still Owned: it starts and ends its own transaction, its true is committed after its own
     * confirmed end and its false follows a settled no-match rollback; its handback leaves the scope's lease held. An
     * explicit JoinHost is refused. A bound root cannot start inside a Basic scope.
     *
     * Inside the authentic current callback of this owner's {@see PdoBoundMatchedMutationTransaction} it is one
     * subordinate sequential resource scope of that root, not a second root or transaction owner: its attempts join
     * the root transaction (a true is PendingHost), an explicit Owned is refused, and its handback never releases or
     * ends the root. Scopes never nest or overlap, and a scope cannot start while an operation, hostWork or cleanup is
     * pending; those refusals are made in memory, before any driver access.
     *
     * The payload returns only after the callback returned, no stop was recorded and the same session was proven again
     * in its expected state (idle for Basic, active inside a root) under the scope's own authority; the callback's
     * return alone is never that proof. A false or null payload is an ordinary result, not a rollback command. A
     * callback that throws stops the resource without any further I/O and its exact Throwable escapes unchanged. A
     * callback that returns after a stop returns no payload: the exact recorded primary escapes, or a
     * {@see TransactionExecutionException} when none is alive. After any stop the scope's lease is retired, never
     * released, for as long as the PDO object lives.
     *
     * @template TResult
     *
     * @param callable(PdoMatchedMutationOwner): TResult $work Receives this same owner exactly once.
     *
     * @return TResult
     *
     * @throws TransactionLifecycleException When this object was not created by a factory, or a scope would nest, overlap
     *     or start while an operation, hostWork or cleanup is pending.
     * @throws InvalidTransactionConfigurationException When the connection no longer exists, is claimed, leased, retired
     *     or stopped, or does not qualify for a Basic scope (a known refusal hands back only the scope's own lease).
     * @throws TransactionExecutionException When an admission or boundary proof the library performed could not be
     *     confirmed, the scope's authority was lost, or the callback returned after a stop without a live recorded primary.
     * @throws Throwable The first callback, driver or Host throwable is preserved unchanged.
     */
    public function scope(callable $work): mixed
    {
        $registration = $this->issued();
        $pdo = $registration->connection() ?? throw new InvalidTransactionConfigurationException('The owner\'s connection no longer exists.');
        $current = TransactionConnectionClaim::currentFrame($pdo, $registration);
        if ($current === null && TransactionConnectionClaim::parentRelation($pdo, $registration) !== null) {
            throw new TransactionLifecycleException('A resource scope cannot start in this phase of the owner.');
        }
        if ($current !== null) {
            if ($current->subordinate || ! $current->joinsHost) {
                throw new TransactionLifecycleException('A resource scope cannot be nested inside another resource scope.');
            }
            if (TransactionConnectionClaim::isStopped($pdo)) {
                throw new InvalidTransactionConfigurationException('The connection is stopped.');
            }
            $lease = TransactionConnectionClaim::acquireScopeLease($pdo, $current)
                ?? throw new TransactionLifecycleException('A resource scope cannot start while an operation, hostWork or cleanup of the root is pending.');
            $frame = new MatchedMutationResourceFrame(true, true, $lease, $current);
            $frame->session = $current->session;
            if (! TransactionConnectionClaim::openFrame($pdo, $frame)) {
                $lost = new TransactionExecutionException('The resource scope could not take its authority.');
                self::fenceFrame($pdo, $frame, $lost);

                throw $lost;
            }

            return $this->runFrame($pdo, $registration, $frame, $work);
        }

        // A known refusal is decided in memory and touches nothing of another participant.
        $lease = TransactionConnectionClaim::tryAcquireLease($pdo, $registration)
            ?? throw new InvalidTransactionConfigurationException('The connection is already claimed, retired or registered to another owner.');
        $frame = new MatchedMutationResourceFrame(false, false, $lease);
        $gate = static fn(): bool => TransactionConnectionClaim::isFrameGateOpen($pdo, $frame);
        $recorder = new MatchedMutationFailureRecorder();
        try {
            $session = MatchedMutationResourceProof::admit(
                $pdo::class === PDO::class || $pdo::class === \Pdo\Mysql::class,
                MatchedMutationDriver::attributeReader($pdo, $gate, $recorder),
                static fn(): mixed => $pdo->getAttribute(PDO::ATTR_ERRMODE),
                new MatchedMutationDriver($pdo, $gate, $recorder),
                $gate,
                $registration->guardedNonStrict,
                $recorder,
                new MatchedMutationAdmissionRecord(),
                'The resource scope admission could not be confirmed.',
            );
        } catch (Throwable $unproven) {
            // An unproven admission probe: the resource is stopped and the lease retired; no recovery probe.
            self::fenceFrame($pdo, $frame, $unproven);

            throw $unproven;
        }
        if ($session === null) {
            // A known refusal after the admission reads, before any workload: only this scope's own lease is handed back.
            TransactionConnectionClaim::releaseLease($pdo, $lease);

            throw new InvalidTransactionConfigurationException('The connection does not qualify for a resource scope.');
        }
        $frame->session = $session;
        if (! TransactionConnectionClaim::openFrame($pdo, $frame)) {
            $lost = new TransactionExecutionException('The resource scope could not take its authority.');
            self::fenceFrame($pdo, $frame, $lost);

            throw $lost;
        }

        return $this->runFrame($pdo, $registration, $frame, $work);
    }

    /**
     * Invokes a trusted Host callback once with this owner's exact PDO, only inside the authentic current resource scope
     * or root callback of this owner, and returns its result unchanged after the boundary proof. It is not a proxy, a
     * command engine or a sandbox: the library cannot see or fence what the callback does with the raw PDO.
     *
     * The callback must serialize every raw alias, keep the session and transaction (no end, replacement, reconnect,
     * setting change, savepoint or DDL), close every cursor it opens, prove its own resource acquisition and release,
     * and throw the genuine failure instead of hiding a false return, a failed read or a failed cursor close. Its result
     * proves nothing by itself: after it returns, the library proves the same session in its expected state (idle for a
     * Basic scope, active inside a root) under the current scope's authority; a failed proof stops the resource.
     *
     * A Throwable of the callback escapes unchanged and stops the resource at once: no invented receipt, no cleanup
     * eligibility, no probe, release or rollback follows. It invalidates any earlier cleanup candidate of the scope.
     * It is refused, in memory and before any driver access, outside a scope or root of this owner and while an
     * operation, another hostWork or cleanup is pending; after a stop it is refused as well.
     *
     * @template TResult
     *
     * @param callable(PDO): TResult $work Receives the exact registered PDO exactly once.
     *
     * @return TResult
     *
     * @throws TransactionLifecycleException When this object was not created by a factory, or outside a current scope or
     *     root of this owner, or while an operation, hostWork or cleanup is pending.
     * @throws InvalidTransactionConfigurationException When the connection no longer exists or the scope is stopped.
     * @throws TransactionExecutionException When the boundary proof could not be confirmed.
     * @throws Throwable The callback's or a driver's Throwable is preserved unchanged.
     */
    public function hostWork(callable $work): mixed
    {
        $registration = $this->issued();
        $pdo = $registration->connection() ?? throw new InvalidTransactionConfigurationException('The owner\'s connection no longer exists.');
        $frame = TransactionConnectionClaim::currentFrame($pdo, $registration)
            ?? throw new TransactionLifecycleException('Host work runs only inside a current resource scope or root transaction of this owner.');
        if ($frame->stopFirst !== null || TransactionConnectionClaim::isStopped($pdo)) {
            throw new InvalidTransactionConfigurationException('The resource scope is stopped.');
        }
        if (! TransactionConnectionClaim::enterHostWork($pdo, $frame)) {
            throw new TransactionLifecycleException('Host work cannot start while an operation, hostWork or cleanup is pending.');
        }
        $returned = false;
        $failure = null;
        try {
            $result = $work($pdo);
            $returned = true;
        } catch (Throwable $caught) {
            $failure = $caught;
        } finally {
            // Also reached when an abandoned Fiber unwinds: memory only, an unreturned callback stops the resource.
            TransactionConnectionClaim::leaveHostWork($pdo, $frame);
            if (! $returned) {
                self::stopFrame($pdo, $frame, $failure);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
        self::requireBoundary($pdo, $frame, $registration->guardedNonStrict);

        return $result;
    }

    /**
     * Restriction only: reports the primary failure of a composite, gives at most one bounded cleanup window when the
     * library itself proves it is qualified, and then stops the current resource for good. It is not a retry, a grant
     * of SQL or a recovery: after it returns, preserve, rethrow or translate your exact primary.
     *
     * It acts only inside the authentic current resource scope or root callback of this owner, with no operation,
     * hostWork or cleanup pending. The cleanup is qualified only when $first is exactly the first Throwable of the
     * latest bound matched operation of this same scope, that operation's authentic handback proved a usable resource
     * (a confirmed rollback and idle connection for Basic, a confirmed local undo with the root transaction still active
     * inside a root), no work happened since, and the scope's authority is current. A known refusal (NoAccess), a
     * DiscardRequired end, an operation of another scope or owner, a wrapper or translation of the first, an older
     * failure, any later hostWork, operation or scope, and a stop or retirement are never qualified.
     *
     * When qualified and a closure is given, the eligibility is consumed and CleanupOnly entered before the closure is
     * called, exactly once and without arguments: it is the Host's trusted release of the resource it proved it acquired,
     * using the exact PDO it captured, validating an affirmative result and closing every cursor. While it runs every
     * participating access (operation, hostWork, scope, root end, another cleanup) is refused. Its return grants
     * nothing, and a Throwable it throws is kept as a secondary failure only. In every other case the closure is never
     * called. In every case, even after a successful cleanup, a failed or interrupted one, the current resource is then
     * stopped: no further probe, diagnostic, application SQL, release, rollback or commit is made through participating
     * APIs, the enclosing scope or root returns no payload, and a root sends nothing more.
     *
     * No timing of the server's release, disposal or rollback is promised. A Basic write committed before a failed
     * release can already be durable; inside a root, earlier pending writes may stay unsettled on the server and cannot
     * be described as rolled back. Stop every alias and dispose of or reconcile the actual connection through its real
     * owner; never release or replay from a replacement session.
     *
     * @param Throwable $first The exact primary failure the composite caught.
     * @param (callable(): mixed)|null $cleanup The trusted release, called at most once and only when qualified.
     *
     * @throws TransactionLifecycleException When this object was not created by a factory, outside a current scope or root
     *     of this owner, or while an operation, hostWork or cleanup is pending; nothing is changed then.
     */
    public function stopAfterCompositeFailure(Throwable $first, ?callable $cleanup = null): void
    {
        $registration = $this->issued();
        $pdo = $registration->connection()
            ?? throw new TransactionLifecycleException('A composite stop needs a current resource scope or root transaction of this owner.');
        $frame = TransactionConnectionClaim::currentFrame($pdo, $registration)
            ?? throw new TransactionLifecycleException('A composite stop needs a current resource scope or root transaction of this owner.');
        if (TransactionConnectionClaim::isPhaseBusy($pdo)) {
            throw new TransactionLifecycleException('A composite stop cannot be reported while an operation, hostWork or cleanup is pending.');
        }
        // Memory only and atomic: the current candidate is consumed whether or not it qualifies.
        $opened = $cleanup !== null && TransactionConnectionClaim::enterCleanup($pdo, $frame, $first);
        $frame->candidate = null;
        try {
            if ($opened) {
                try {
                    $cleanup();
                } catch (Throwable $secondary) {
                    // Secondary only: it never replaces, wraps or precedes the primary.
                    $frame->secondary ??= $secondary;
                }
            }
        } finally {
            if ($opened) {
                TransactionConnectionClaim::leaveCleanup($pdo, $frame);
            }
            // Sticky, even after a successful cleanup, a failed one or an interrupted one.
            self::stopFrame($pdo, $frame, $first);
        }
    }

    /**
     * Runs an opened frame's work phase once and settles exactly its own lease.
     *
     * @template TResult
     *
     * @param callable(PdoMatchedMutationOwner): TResult $work
     *
     * @return TResult
     */
    private function runFrame(#[SensitiveParameter] PDO $pdo, MatchedMutationOwnerRegistration $registration, MatchedMutationResourceFrame $frame, callable $work): mixed
    {
        $returned = false;
        $failure = null;
        try {
            $payload = $work($this);
            $returned = true;
        } catch (Throwable $caught) {
            $failure = $caught;
        } finally {
            // Also reached when an abandoned Fiber unwinds: memory only. An escaping or interrupted composite sends no
            // further I/O; the resource is stopped and the scope's own lease retired.
            TransactionConnectionClaim::closeFrame($pdo, $frame);
            if (! $returned) {
                self::fenceFrame($pdo, $frame, $failure);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
        if ($frame->stopFirst !== null || TransactionConnectionClaim::isStopped($pdo)) {
            // A swallowed stop never returns a payload and never probes.
            $cause = $frame->stopFirst ?? TransactionConnectionClaim::stopCause($pdo)
                ?? new TransactionExecutionException('The resource scope was stopped and returns no payload.');
            self::fenceFrame($pdo, $frame, $cause);

            throw $cause;
        }
        self::requireBoundary($pdo, $frame, $registration->guardedNonStrict, true);
        $handedBack = $frame->subordinate
            ? TransactionConnectionClaim::releaseScopeLease($pdo, $frame->lease)
            : TransactionConnectionClaim::releaseLease($pdo, $frame->lease);
        if (! $handedBack) {
            $lost = new TransactionExecutionException('The resource scope could not hand its authority back and the connection is stopped.');
            self::fenceFrame($pdo, $frame, $lost);

            throw $lost;
        }

        return $payload;
    }

    /**
     * The boundary proof of an owning frame under its own memory gate: the same verified session in its expected state.
     * A failure stops the resource (and, at a scope handback, retires its lease) and escapes unchanged.
     */
    private static function requireBoundary(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame, bool $guarded, bool $handback = false): void
    {
        $gate = static fn(): bool => TransactionConnectionClaim::isFrameGateOpen($pdo, $frame);
        try {
            if ($frame->session === null) {
                throw new TransactionExecutionException('The resource scope has no verified session to prove.');
            }
            MatchedMutationResourceProof::requireContinuity(new MatchedMutationDriver($pdo, $gate, new MatchedMutationFailureRecorder()), $gate, $frame->session, $frame->joinsHost, $guarded);
        } catch (Throwable $unproven) {
            $handback ? self::fenceFrame($pdo, $frame, $unproven) : self::stopFrame($pdo, $frame, $unproven);

            throw $unproven;
        }
    }

    /**
     * Sticky stop of the current resource, memory only: keeps the exact primary (never replacing an earlier one) for
     * this frame and its root, consumes any cleanup candidate and records the registry's stop. No lease is released.
     */
    private static function stopFrame(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame, ?Throwable $cause): void
    {
        if ($cause !== null) {
            $frame->stopFirst ??= $cause;
            TransactionConnectionClaim::noteStopCause($pdo, $cause);
        }
        for ($parent = $frame->parent; $parent !== null; $parent = $parent->parent) {
            $parent->stopFirst ??= $frame->stopFirst;
        }
        $frame->candidate = null;
        TransactionConnectionClaim::stopAuthority($pdo);
    }

    /** Stops the resource and retires exactly this frame's own lease; nothing of another participant is touched. */
    private static function fenceFrame(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame, ?Throwable $cause): void
    {
        self::stopFrame($pdo, $frame, $cause);
        $frame->subordinate
            ? TransactionConnectionClaim::retireScopeLease($pdo, $frame->lease)
            : TransactionConnectionClaim::retireLease($pdo, $frame->lease);
    }

    private static function register(#[SensitiveParameter] PDO $pdo, bool $guardedNonStrict): self
    {
        $registration = new MatchedMutationOwnerRegistration($pdo, $guardedNonStrict);
        TransactionConnectionClaim::register($pdo, $registration);
        $owner = new self();
        $owner->registration = $registration;

        return $owner;
    }

    private function issued(): MatchedMutationOwnerRegistration
    {
        return $this->registration ?? throw new TransactionLifecycleException('A matched mutation owner must be created by one of its factories.');
    }

    private function __clone() {}

    /**
     * @return array<array-key, mixed>
     *
     * @throws TransactionLifecycleException Always. An owner is bound to a live connection.
     */
    public function __serialize(): array
    {
        throw new TransactionLifecycleException('A matched mutation owner cannot be serialized.');
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws TransactionLifecycleException Always, without reading any serialized field.
     */
    public function __unserialize(array $data): void
    {
        throw new TransactionLifecycleException('A matched mutation owner cannot be restored from serialized data.');
    }
}
