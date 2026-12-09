<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Closure;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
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
     * ends the root. Scopes never nest or overlap, and a scope cannot start while an operation, hostWork, cleanup or
     * boundary proof is pending; those refusals are made in memory, before any driver access.
     *
     * The payload returns only after the callback returned, no stop was recorded and the same session was proven again
     * in its expected state (idle for Basic, active inside a root) under the scope's own authority; the callback's
     * return alone is never that proof. A false or null payload is an ordinary result, not a rollback command. A
     * callback that throws stops the resource without any further I/O and its exact Throwable escapes unchanged; work
     * that never returned (an abandoned Fiber) is fenced with its phase pending and no invented cause. A
     * callback that returns after a stop returns no payload: the exact recorded primary escapes, or a
     * {@see TransactionExecutionException} when none is alive. After any stop the scope's lease is retired, never
     * released, for as long as the PDO object lives. When the scope has ended (handed back or fenced) its frame lets go
     * of what it still retains and of a payload it will not return (invalidated candidates may already have been let go
     * of earlier, by a fresh attempt that found the frame idle, and an unreturned hostWork result when that hostWork
     * ended): a Throwable of that release never replaces an escaping one or an abandoned Fiber's unwinding, and after
     * an authentic handback it escapes itself, the handback standing.
     *
     * @template TResult
     *
     * @param callable(PdoMatchedMutationOwner): TResult $work Receives this same owner exactly once.
     *
     * @return TResult
     *
     * @throws TransactionLifecycleException When this object was not created by a factory, or a scope would nest, overlap
     *     or start while an operation, hostWork, cleanup or boundary proof is pending.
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
            if ($current->stopFirst !== null || TransactionConnectionClaim::isStopped($pdo) || TransactionConnectionClaim::isRetired($pdo)) {
                throw new InvalidTransactionConfigurationException('The connection is stopped.');
            }
            $lease = TransactionConnectionClaim::acquireScopeLease($pdo, $current)
                ?? throw new TransactionLifecycleException('A resource scope cannot start while an operation, hostWork, cleanup or proof of the root is pending.');
            $frame = new MatchedMutationResourceFrame(true, true, $lease, $current);
            // A subordinate scope shares its root's verified session: every later boundary compares against it.
            $frame->session = $current->session;

            return $this->runFrame($pdo, $registration, $frame, $work, null);
        }

        // A known refusal is decided in memory and touches nothing of another participant.
        $lease = TransactionConnectionClaim::tryAcquireLease($pdo, $registration)
            ?? throw new InvalidTransactionConfigurationException('The connection is already claimed, retired or registered to another owner.');
        $frame = new MatchedMutationResourceFrame(false, false, $lease);
        $guarded = $registration->guardedNonStrict;
        // The qualified admission runs inside the frame's own proof phase: every participating access is refused meanwhile.
        $admit = static function () use ($pdo, $frame, $guarded): ?array {
            $gate = static fn(): bool => TransactionConnectionClaim::isProofGateOpen($pdo, $frame);
            $recorder = new MatchedMutationFailureRecorder();

            return MatchedMutationResourceProof::admit(
                $pdo::class === PDO::class || $pdo::class === \Pdo\Mysql::class,
                MatchedMutationDriver::attributeReader($pdo, $gate, $recorder),
                static fn(): mixed => $pdo->getAttribute(PDO::ATTR_ERRMODE),
                new MatchedMutationDriver($pdo, $gate, $recorder),
                $gate,
                $guarded,
                $recorder,
                new MatchedMutationAdmissionRecord(),
                'The resource scope admission could not be confirmed.',
            );
        };

        return $this->runFrame($pdo, $registration, $frame, $work, $admit);
    }

    /**
     * Invokes a trusted Host callback once with this owner's exact PDO, only inside the authentic current resource scope
     * or root callback of this owner, and returns its result unchanged after the boundary proof. It is not a proxy, a
     * command engine or a sandbox: the library cannot see or fence what the callback does with the raw PDO.
     *
     * The callback must serialize every raw alias, keep the session and transaction (no end, replacement, reconnect,
     * setting change, savepoint or DDL), close every cursor it opens, prove its own resource acquisition and release,
     * and throw the genuine failure instead of hiding a false return, a failed read or a failed cursor close. Its result
     * proves nothing by itself: after it returns, the hostWork phase moves directly into the frame's boundary proof, which
     * proves the same session in its expected state (idle for a Basic scope, active inside a root) under the current
     * frame's authority; no other participating access can start between the two. A failed or interrupted proof stops
     * the resource. A proof that failed by throwing has completed: its exact failure escapes, the stop stays, and the Host
     * may still report that same primary to stopAfterCompositeFailure() from the current scope (it gets zero cleanup). A
     * proof that never returned (an abandoned Fiber) stays pending, and the scope is fenced.
     * A result that will not be returned (a failed, refused or interrupted proof) is let go of as soon as this hostWork
     * ends, after the stop is recorded and even while the enclosing scope continues; a Throwable of its destruction
     * never escapes.
     *
     * A Throwable of the callback escapes unchanged and stops the resource at once: no invented receipt, no cleanup
     * eligibility, no probe, release or rollback follows. It invalidates any earlier cleanup candidate of the scope.
     * It is refused, in memory and before any driver access, outside a scope or root of this owner and while an
     * operation, another hostWork, cleanup or boundary proof is pending; after a stop it is refused as well. A callback
     * that never returns (an abandoned Fiber) stops the resource, and a scope or root that ends while it is pending
     * returns no payload.
     *
     * @template TResult
     *
     * @param callable(PDO): TResult $work Receives the exact registered PDO exactly once.
     *
     * @return TResult
     *
     * @throws TransactionLifecycleException When this object was not created by a factory, or outside a current scope or
     *     root of this owner, or while an operation, hostWork, cleanup or boundary proof is pending.
     * @throws InvalidTransactionConfigurationException When the connection no longer exists or the scope is stopped.
     * @throws TransactionExecutionException When the boundary proof could not be confirmed (a library-detected or
     *     driver-returned failure of that proof is its previous) or the frame's authority was lost.
     * @throws Throwable The callback's Throwable, or a genuine external driver Throwable of the proof, is preserved unchanged.
     */
    public function hostWork(callable $work): mixed
    {
        $registration = $this->issued();
        $pdo = $registration->connection() ?? throw new InvalidTransactionConfigurationException('The owner\'s connection no longer exists.');
        $frame = TransactionConnectionClaim::currentFrame($pdo, $registration)
            ?? throw new TransactionLifecycleException('Host work runs only inside a current resource scope or root transaction of this owner.');
        if (TransactionConnectionClaim::isPhaseBusy($pdo)) {
            throw new TransactionLifecycleException('Host work cannot start while an operation, hostWork, cleanup or proof is pending.');
        }
        if ($frame->stopFirst !== null || TransactionConnectionClaim::isStopped($pdo) || TransactionConnectionClaim::isRetired($pdo)) {
            throw new InvalidTransactionConfigurationException('The resource scope is stopped.');
        }
        if (! TransactionConnectionClaim::enterHostWork($pdo, $frame)) {
            throw new TransactionLifecycleException('Host work cannot start while an operation, hostWork, cleanup or proof is pending.');
        }
        $settled = false;
        $failure = null;
        $result = null;
        try {
            try {
                $result = $work($pdo);
            } catch (Throwable $thrown) {
                // The callback returned control by throwing: its phase ends and the resource is stopped below.
                TransactionConnectionClaim::failHostWork($pdo, $frame);

                throw $thrown;
            }
            if (! TransactionConnectionClaim::finishHostWork($pdo, $frame)) {
                throw self::recordedCause($pdo, $frame, 'The Host work boundary lost its authority.');
            }
            try {
                self::requireBoundary($pdo, $frame, $registration->guardedNonStrict, 'The Host work boundary proof could not be confirmed.');
            } catch (Throwable $proofFailure) {
                // The proof completed by throwing: it returned control, so its phase is over. The stop with this exact
                // first cause is recorded first; ending the phase grants nothing (no probe, end or cleanup follows), it
                // only lets the Host report this same primary from the still-current scope without a lifecycle refusal.
                self::stopFrame($pdo, $frame, $proofFailure);
                TransactionConnectionClaim::failProof($pdo, $frame);

                throw $proofFailure;
            }
            if (! TransactionConnectionClaim::leaveProof($pdo, $frame)) {
                throw self::recordedCause($pdo, $frame, 'The Host work boundary lost its authority.');
            }
            $settled = true;

            return $result;
        } catch (Throwable $caught) {
            $failure = $caught;

            throw $caught;
        } finally {
            // Also reached when an abandoned Fiber unwinds during the callback or its proof: memory only. Any end without
            // the proven boundary stops the resource and leaves every pending fact in place; no probe, release or rollback.
            // A result that will not be returned is let go of under control, so it never replaces the escaping cause.
            if (! $settled) {
                self::stopFrame($pdo, $frame, $failure);
                MatchedMutationResourceFrame::discard($result);
            }
        }
    }

    /**
     * Restriction only: reports the primary failure of a composite, gives at most one bounded cleanup window when the
     * library itself proves it is qualified, and then stops the current resource for good. It is not a retry, a grant
     * of SQL or a recovery: after it returns, preserve, rethrow or translate your exact primary.
     *
     * It acts only inside the authentic current resource scope or root callback of this owner, with no operation,
     * hostWork, cleanup or boundary proof pending. The cleanup is qualified only when $first is exactly the first
     * Throwable of the latest bound matched operation of this same scope, that operation's authentic handback proved a
     * usable resource (a confirmed rollback and idle connection for Basic, a confirmed local undo with the root
     * transaction still active inside a root), no work happened since (a later attempt invocation counts, even one
     * refused before it took a lease), and the scope's authority is current. A known refusal (NoAccess), a
     * DiscardRequired end, an operation of another scope or owner, a wrapper or translation of the first, an older
     * failure, any later hostWork, operation or scope, and a stop or retirement are never qualified.
     *
     * The eligibility is consumed and the stop with its first cause recorded before anything runs. When qualified and a
     * closure is given, CleanupOnly is entered and the closure is called exactly once without arguments: it is the
     * Host's trusted release of the resource it proved it acquired, using the exact PDO it captured, validating an
     * affirmative result and closing every cursor. While it runs every participating access (operation, hostWork,
     * scope, root end, another cleanup) is refused. Its return grants nothing, and a Throwable it throws is kept as a
     * secondary failure only. In every other case the closure is never called. In every case the current resource is
     * stopped: no further probe, diagnostic, application SQL, release, rollback or commit is made through participating
     * APIs, the enclosing scope or root returns no payload, and a root sends nothing more. A first cause recorded
     * earlier (a stopped or retired operation, an earlier report) is never replaced by a later report.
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
     *     of this owner, or while an operation, hostWork, cleanup or boundary proof is pending; nothing is changed then.
     */
    public function stopAfterCompositeFailure(Throwable $first, ?callable $cleanup = null): void
    {
        $registration = $this->issued();
        $pdo = $registration->connection()
            ?? throw new TransactionLifecycleException('A composite stop needs a current resource scope or root transaction of this owner.');
        $frame = TransactionConnectionClaim::currentFrame($pdo, $registration)
            ?? throw new TransactionLifecycleException('A composite stop needs a current resource scope or root transaction of this owner.');
        if (TransactionConnectionClaim::isPhaseBusy($pdo)) {
            throw new TransactionLifecycleException('A composite stop cannot be reported while an operation, hostWork, cleanup or proof is pending.');
        }
        // Memory only and atomic: the current candidate is consumed whether or not it qualifies. It is only moved
        // aside: the frame lets go of it when it ends, so no Host destruction runs before the primary and the stop are
        // recorded.
        $opened = $cleanup !== null && TransactionConnectionClaim::enterCleanup($pdo, $frame, $first);
        $frame->invalidateCandidate();
        // The stop and its first cause are recorded before the closure runs, so a suspended or interrupted cleanup can
        // never leave the resource unstopped or the cause unrecorded.
        self::stopFrame($pdo, $frame, $first);
        if (! $opened) {
            return;
        }
        try {
            $cleanup();
        } catch (Throwable $secondary) {
            // Secondary only: it never replaces, wraps or precedes the primary. A cleanup resumed after its frame ended
            // has it let go of under control at once; nothing is retained on an ended frame.
            $frame->keepSecondary($secondary);
        } finally {
            TransactionConnectionClaim::leaveCleanup($pdo, $frame);
        }
    }

    /**
     * The whole lifecycle of one resource frame (admission when given, callback, handback proof and own handback) under
     * one protection: only a proven handback of exactly its own lease ends it normally. Every other exit, an abandoned
     * Fiber included, fences the frame in memory: stop, retire exactly its own lease, no probe, no SQL.
     *
     * @template TResult
     *
     * @param callable(PdoMatchedMutationOwner): TResult $work
     * @param (\Closure(): (array{id: string, autocommit: int, version: string, sqlMode: string, foreignKeys: int, uniqueChecks: int, isolation: string, readOnly: int}|null))|null $admit
     *     The Basic scope's qualified admission, run in the frame's proof phase; null for a subordinate scope.
     *
     * @return TResult
     */
    private function runFrame(#[SensitiveParameter] PDO $pdo, MatchedMutationOwnerRegistration $registration, MatchedMutationResourceFrame $frame, callable $work, ?\Closure $admit): mixed
    {
        $settled = false;
        $returning = false;
        $failure = null;
        $payload = null;
        try {
            if (! TransactionConnectionClaim::openFrame($pdo, $frame, $admit !== null)) {
                throw new TransactionExecutionException('The resource scope could not take its authority.');
            }
            if ($admit !== null) {
                $session = $admit();
                if ($session === null) {
                    // A known refusal after the admission reads, before any workload: exactly this scope's own lease is
                    // handed back, and only through an authentic transition; otherwise the frame is fenced below.
                    $refusal = new InvalidTransactionConfigurationException('The connection does not qualify for a resource scope.');
                    $settled = TransactionConnectionClaim::handBackFrame($pdo, $frame);

                    throw $refusal;
                }
                $frame->session = $session;
                if (! TransactionConnectionClaim::beginWork($pdo, $frame)) {
                    throw new TransactionExecutionException('The resource scope could not take its authority.');
                }
            }
            $payload = $work($this);
            // A normal return is not a handback: a recorded stop, a lost lease or any unfinished child, hostWork,
            // cleanup or proof returns no payload and sends nothing.
            if ($frame->stopFirst !== null || ! TransactionConnectionClaim::enterProof($pdo, $frame)) {
                throw self::recordedCause($pdo, $frame, 'The resource scope was stopped or left work unfinished and returns no payload.');
            }
            self::requireBoundary($pdo, $frame, $registration->guardedNonStrict, 'The resource scope handback proof could not be confirmed.');
            if (! TransactionConnectionClaim::handBackFrame($pdo, $frame)) {
                throw new TransactionExecutionException('The resource scope could not hand its authority back and the connection is stopped.');
            }
            $settled = true;
            $returning = true;
        } catch (Throwable $caught) {
            $failure = $caught;
        } finally {
            if (! $settled) {
                self::fenceFrame($pdo, $frame, $failure);
            }
            // The frame has ended (handed back or fenced): only now does it let go of what it retained, and of a
            // payload it will not return. While a Throwable escapes (or an abandoned Fiber unwinds) nothing of that
            // release can escape in front of it.
            if (! $returning) {
                $frame->release(true, false);
                MatchedMutationResourceFrame::discard($payload);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
        // After an authentic handback the first Throwable of the release escapes itself; the handback stands. A Fiber
        // abandoned inside that release lets go of what is left (and of the payload) under control, no Throwable of
        // that escaping in front of its unwinding.
        $released = null;
        $returning = false;
        try {
            $released = $frame->release(true, true);
            $returning = $released === null;
        } finally {
            if (! $returning) {
                $frame->release(true, false);
                MatchedMutationResourceFrame::discard($payload);
            }
        }
        if ($released !== null) {
            throw $released;
        }

        return $payload;
    }

    /**
     * The exact recorded first cause of a stopped frame (the earliest one still alive), or a library-created
     * TransactionExecutionException with this message when none is alive. Memory only; it never probes.
     */
    private static function recordedCause(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame, string $message): Throwable
    {
        return TransactionConnectionClaim::stopCause($pdo) ?? $frame->stopFirst ?? new TransactionExecutionException($message);
    }

    /**
     * The boundary proof of an owning frame, inside its own proof phase and under its proof gate: the same verified
     * session in its expected state. A library-detected or driver-returned failure of this proof leaves as a
     * {@see TransactionExecutionException} with that failure as its previous; a genuine external Throwable leaves
     * unchanged. The caller stops or fences the frame.
     */
    private static function requireBoundary(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame, bool $guarded, string $unconfirmed): void
    {
        $gate = static fn(): bool => TransactionConnectionClaim::isProofGateOpen($pdo, $frame);
        $recorder = new MatchedMutationFailureRecorder();
        if ($frame->session === null) {
            throw new TransactionExecutionException('The resource scope has no verified session to prove.');
        }
        try {
            MatchedMutationResourceProof::requireContinuity(new MatchedMutationDriver($pdo, $gate, $recorder), $gate, $frame->session, $frame->joinsHost, $guarded);
        } catch (Throwable $failure) {
            $source = $recorder->sourceOf($failure);

            throw $source === Source::LibraryDetected || $source === Source::DriverReturnedFailure
                ? new TransactionExecutionException($unconfirmed, previous: $failure)
                : $failure;
        }
    }

    /**
     * Sticky stop of the current resource, memory only: the frame keeps its first cause, never replacing an earlier one:
     * a cause already recorded on the connection (a retired or stopped operation) stays first. Consumes any cleanup
     * candidate and records the registry's stop. No lease is released.
     */
    private static function stopFrame(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame, ?Throwable $cause): void
    {
        // A late continuation of an ended frame records the registry's stop only: nothing is retained on an ended
        // frame.
        if (! $frame->hasEnded()) {
            $frame->stopFirst ??= TransactionConnectionClaim::stopCause($pdo) ?? $cause;
        }
        if ($cause !== null) {
            TransactionConnectionClaim::noteStopCause($pdo, $cause);
        }
        for ($parent = $frame->parent; $parent !== null; $parent = $parent->parent) {
            if (! $parent->hasEnded()) {
                $parent->stopFirst ??= $frame->stopFirst ?? TransactionConnectionClaim::stopCause($pdo) ?? $cause;
            }
        }
        $frame->invalidateCandidate();
        TransactionConnectionClaim::stopAuthority($pdo);
    }

    /**
     * Stops the resource, ends the frame's current status and retires exactly this frame's own lease; nothing of another
     * participant is touched and no pending fact is cleared as if it had finished.
     */
    private static function fenceFrame(#[SensitiveParameter] PDO $pdo, MatchedMutationResourceFrame $frame, ?Throwable $cause): void
    {
        self::stopFrame($pdo, $frame, $cause);
        TransactionConnectionClaim::closeFrame($pdo, $frame);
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
