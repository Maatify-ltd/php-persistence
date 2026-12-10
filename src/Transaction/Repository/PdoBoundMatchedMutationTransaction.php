<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as MatchedFailureSite;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as MatchedFailureSource;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as MatchedStage;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use PDO;
use SensitiveParameter;
use Throwable;

/**
 * One owner-issued, one-shot root transaction around several bound matched mutations on the owner's exact PDO.
 * Added in 1.2.0, absent from 1.1.0. Obtain it only from {@see PdoMatchedMutationOwner::newTransaction()}; it has no
 * public constructor, factory, token, reset, release or grant.
 *
 *     $root = $owner->newTransaction();
 *     $result = $root->run(static function (PdoMatchedMutationOwner $context) use ($pdo, $plan, $identity, $assignments): bool {
 *         return $context->newAttempt()->runByIdentity($pdo, $plan, $identity, $assignments);
 *     });
 *
 * {@see self::run()} consumes this object before any validation or I/O, takes the owner's exclusive lease and
 * starts one explicit READ WRITE transaction on an idle, eligible connection, on the same verified lifecycle as
 * {@see PdoOneShotTransactionAttempt}: same-session proof and a witness savepoint, then, only while the root's
 * authority is current, no child is pending and every preceding step and proof succeeded, one COMMIT after the
 * callback returned (a ROLLBACK is requested after it threw, under the same conditions, and is never guaranteed),
 * never a chain or release, and no blind end after a lost reply or an unconfirmed step. An acknowledged end stays
 * acknowledged even when the idle confirmation or the handoff then fails; the payload returns only after the
 * verified settlement and the authentic handback. It passes the owner to the callback exactly once. Inside the
 * callback every attempt of that same owner, whose mode is selected when it is invoked and not when it is
 * issued, runs as a sequential child: its true is PendingHost, never
 * committed, and its own receipt and E1 view stay historical. An explicit Owned child is refused; so is any raw,
 * legacy or foreign claim, a nested root or a reentry. A raw active transaction is detected by the admission reads
 * and refused before any transaction control or write; a refusal decided in memory (nested root, reentry, a claimed,
 * retired or stopped connection) performs no I/O. The root itself sends no SQL while the callback runs or a child
 * is pending. Inside the callback the same owner may also open one subordinate resource scope at a time and run
 * trusted hostWork and a composite stop (DEC-054); the root's gate stays closed while any of them, a cleanup or a
 * library boundary proof is pending, and only a scope's authentic handback after its proof restores the root's usable
 * authority. A composite stop, or any recorded stop, means the root sends nothing more and returns no payload. A
 * known pre-admission refusal publishes NotAdmitted ownership and a NotStarted outcome, sends no transaction control
 * and hands back only its own lease.
 *
 * Eligibility is the one of {@see PdoBoundMatchedMutationAttempt} (exact native class, mysql, non-persistent,
 * default statement class, same-session stable idle with autocommit, READ-COMMITTED or REPEATABLE-READ, read-write,
 * foreign key and unique checks on, strict or the owner's guarded non-strict profile), under error mode EXCEPTION,
 * WARNING or SILENT. Nothing in the Host's attributes or session is changed.
 *
 * A callback that throws keeps its exact Throwable and requests a rollback; the rollback is sent only while the
 * authority is current and every handoff is usable, and is never guaranteed. When the authority is stopped, lost
 * or a child is unfinished it sends nothing more, and the receipt stays conservative (no fabricated driver code). A callback that swallowed a stop never commits and never returns a payload: the recorded stop cause, or a
 * {@see TransactionExecutionException}, escapes. A payload of false or null is not a rollback command and no
 * decision or retry exists. The connection stays the Host's: it keeps serialized use, raw aliases, DDL and open
 * cursors out of the callback, and this class is not a sandbox for them.
 *
 * {@see self::transactionOutcome()} observes the root without mutation; {@see self::settlement()} is null before
 * and during the call, then one immutable {@see TransactionAttemptSettlementDTO}. Objects of this class are not
 * cloneable; serialization and restoration are refused with {@see TransactionLifecycleException}.
 */
final class PdoBoundMatchedMutationTransaction
{
    private ?MatchedMutationOwnerRegistration $registration = null;

    private ?PdoMatchedMutationOwner $owner = null;

    private bool $started = false;

    private ?TransactionAttemptExecution $execution = null;

    /** The exact first Throwable of this root, published once with the receipt. */
    private ?Throwable $first = null;

    /** Whether run() has completed (returned or thrown): settlement() and failureOf() stay withheld until then. */
    private bool $completed = false;

    /** @var array{TransactionAttemptSettlementDTO, ?Throwable}|null The engine's pre-handback terminal proof; memory only, never public. */
    private ?array $proof = null;

    private function __construct(MatchedMutationOwnerRegistration $registration, PdoMatchedMutationOwner $owner)
    {
        $this->registration = $registration;
        $this->owner = $owner;
    }

    /**
     * Runs the callback once inside the root transaction and returns its result unchanged after the confirmed
     * COMMIT and the authentic handoff of this root's own lease. Only then does the root's frame let go of what it
     * retained: a Throwable of that release escapes itself as this call's first failure (the COMMIT standing, mapped by
     * the receipt) unless another Throwable is already escaping, which keeps its precedence.
     *
     * @template TResult
     *
     * @param callable(PdoMatchedMutationOwner): TResult $work Receives the issuing owner exactly once. Transactional
     *     work through its children, plus its sequential resource scopes, hostWork and composite stop (DEC-054).
     *
     * @return TResult
     *
     * @throws TransactionLifecycleException If this root already ran or reentered, or was not issued by an owner.
     * @throws InvalidTransactionConfigurationException If the connection is ineligible or claimed by another participant.
     * @throws TransactionExecutionException If the admission probe was not confirmed (library-detected or driver-returned failure; the matched exception is its previous), a transaction control or the terminal handoff could not be confirmed, or authority was lost.
     * @throws Throwable The first callback, driver or Host throwable is preserved unchanged.
     */
    public function run(callable $work): mixed
    {
        $registration = $this->registration;
        $owner = $this->owner;
        if ($registration === null || $owner === null) {
            throw new TransactionLifecycleException('A bound matched mutation transaction must be created by its owner.');
        }
        if ($this->started) {
            throw new TransactionLifecycleException('A bound matched mutation transaction can only run once.');
        }
        $this->started = true;
        $execution = $this->execution = new TransactionAttemptExecution();
        $execution->claim();

        $pdo = $registration->connection();
        if ($pdo === null) {
            $gone = new InvalidTransactionConfigurationException('The owner\'s connection no longer exists.');
            $this->first = $gone;
            $execution->refuse($gone);
            $this->completed = true;

            throw $gone;
        }
        // A known refusal is raised here, in a frame without the PDO, and touches no lease or retirement of anyone.
        $lease = TransactionConnectionClaim::tryAcquireLease($pdo, $registration);
        if ($lease === null) {
            $refused = new InvalidTransactionConfigurationException('The connection is already claimed, retired or registered to another owner.');
            $this->first = $refused;
            $execution->refuse($refused);
            $this->completed = true;

            throw $refused;
        }

        $gate = static fn(): bool => TransactionConnectionClaim::isRootGateOpen($pdo, $lease);
        $guarded = $registration->guardedNonStrict;
        $admission = new MatchedMutationAdmissionRecord();
        // The root's owning frame: the parent of its sequential children, its one subordinate resource scope and its
        // hostWork. Any unfinished call that still refers to it (this call, a child attempt that began in it, a
        // suspended cleanup or hostWork, or its subordinate scope's frame as parent) can hold it strongly, also after
        // this call ended, without any authority; the registry refers to it weakly during the callback.
        $frame = new MatchedMutationResourceFrame(true, false, $lease);
        $seam = new MatchedMutationRootSeam(
            static function () use ($pdo, $gate, $guarded, $admission, $frame): ?string {
                $recorder = new MatchedMutationFailureRecorder();

                // Only holders and closures cross into the helper: no library frame of the admission carries the raw PDO.
                return self::admit(
                    $pdo::class === PDO::class || $pdo::class === \Pdo\Mysql::class,
                    MatchedMutationDriver::attributeReader($pdo, $gate, $recorder),
                    static fn(): mixed => $pdo->getAttribute(PDO::ATTR_ERRMODE),
                    new MatchedMutationDriver($pdo, $gate, $recorder),
                    $gate,
                    $guarded,
                    $recorder,
                    $admission,
                    $frame,
                );
            },
            static fn(): bool => TransactionConnectionClaim::enterRootCallback($pdo, $lease, $frame),
            static function () use ($pdo, $lease): void {
                TransactionConnectionClaim::leaveRootCallback($pdo, $lease);
            },
            $gate,
            // The earliest recorded stop cause still alive (a retired child, a hostWork, a subordinate scope or a composite
            // stop, in the order they happened); otherwise the exact primary this root's own frame keeps strongly.
            static fn(): ?Throwable => TransactionConnectionClaim::stopCause($pdo) ?? $frame->stopFirst,
            function (bool $clean) use ($registration, $pdo, $lease): bool {
                // Settles exactly this root's own lease. A stop recorded earlier is never published as clearance, and
                // without the pre-handback terminal proof the lease is fenced, never released.
                $stopped = TransactionConnectionClaim::isStopped($pdo);
                $proved = $this->proof !== null;
                $handedOff = $proved && $clean
                    ? TransactionConnectionClaim::releaseLease($pdo, $lease)
                    : TransactionConnectionClaim::retireLease($pdo, $lease);
                $handedOff = $handedOff && ! $stopped && $proved;
                if (! $handedOff) {
                    $registration->markAuthorityLost();
                    TransactionConnectionClaim::stopAuthority($pdo);
                }

                return $handedOff;
            },
            function (?Throwable $failure): void {
                $this->first = $failure;
            },
            static fn(Throwable $failure): array => $admission->factsOf($failure),
            function (TransactionAttemptSettlementDTO $proof, ?Throwable $first): void {
                $this->proof = [$proof, $first];
            },
        );

        // The payload stays with this call, never with the engine: it is returned only after the frame's release, and a
        // payload that will not be returned is let go of under control.
        $payload = null;
        $callback = static function () use ($work, $owner, &$payload): bool {
            $payload = $work($owner);

            return true;
        };
        $failure = null;
        $released = null;
        $returning = false;
        try {
            try {
                try {
                    $execution->root(new TransactionAttemptConnection($pdo, $gate), $callback, $seam);
                } catch (Throwable $caught) {
                    $failure = $caught;
                }
                if ($failure === null) {
                    // The engine has ended, proven and handed back internally. Only now does the frame let go of what
                    // it retained; the first Throwable of that release is this call's first failure (the confirmed end
                    // stays, and the one receipt maps exactly it), with no driver failure stage, SQLSTATE, rollback or
                    // retry.
                    $released = $frame->release(true, true);
                    if ($released !== null) {
                        $this->first = $released;
                    }
                    $returning = $released === null;
                }
            } finally {
                // After a failure, an escaping release Throwable, or a Fiber abandoned anywhere above (the engine's own
                // decision standing), what is left and a payload that will not be returned are let go of under
                // control, no Throwable of that escaping in front of the one already escaping (or of the unwinding).
                if (! $returning) {
                    $frame->endWithheld($payload);
                }
            }
        } finally {
            // The publication boundary runs no Host code and is the pending finally of every release above: even when
            // the first suspension happens inside that cleanup and the Fiber is abandoned, it is still reached, after
            // all of them. Nothing the Host can observe runs after it in this call.
            $this->completed = true;
        }
        if ($failure !== null) {
            throw $failure;
        }
        if ($released !== null) {
            throw $released;
        }

        return $payload;
    }

    /**
     * The root's qualified admission as a session id, or null for a known refusal: the shared
     * {@see MatchedMutationResourceProof::admit()} with this root's unconfirmed-admission message. The optional frame
     * receives the verified session snapshot.
     *
     * @param \Closure(int): mixed $read
     * @param \Closure(): mixed $mode
     * @param \Closure(): bool $gate
     */
    private static function admit(
        bool $exactClass,
        \Closure $read,
        \Closure $mode,
        MatchedMutationDriver $driver,
        \Closure $gate,
        bool $guarded,
        MatchedMutationFailureRecorder $recorder,
        MatchedMutationAdmissionRecord $admission,
        ?MatchedMutationResourceFrame $frame = null,
    ): ?string {
        $session = MatchedMutationResourceProof::admit($exactClass, $read, $mode, $driver, $gate, $guarded, $recorder, $admission, 'The bound transaction admission could not be confirmed.');
        if ($frame !== null) {
            // The verified snapshot the root's hostWork and subordinate scope boundary proofs compare against.
            $frame->session = $session;
        }

        return $session['id'] ?? null;
    }

    /**
     * Read-only observation, no I/O: null before the call, NotStarted before START was dispatched, Unknown after
     * dispatch without an acknowledged end, Lost only for an established loss, and Committed or RolledBack as soon as
     * that end was acknowledged, staying so through a failed confirmation or handoff. Reading never changes it.
     */
    public function transactionOutcome(): ?TransactionAttemptTransactionOutcomeEnum
    {
        return $this->execution?->liveTransaction();
    }

    /**
     * Null before and during the call (also while its frame lets go of what it retained), then the one immutable
     * receipt of this root, without I/O. It describes only this root and the PDO it used, and grants no recovery or
     * reuse authority. Read it, and act on its host action, before any further SQL on the PDO.
     */
    public function settlement(): ?TransactionAttemptSettlementDTO
    {
        return $this->completed ? $this->execution?->settlement() : null;
    }

    /**
     * The same terminal receipt of this root, only for the exact first Throwable of its first completed
     * invocation: including a known first-invocation admission refusal, or the exact translated or wrapped object
     * that escaped its callback. Before or during that invocation, for a later repeat or reentry refusal, for a
     * different or foreign object (including a later wrapper or translation of the first), or when no first failure
     * exists, it returns null. Memory only, historical, never authority; it remains readable after the lease ended,
     * the connection was retired or collected.
     */
    public function failureOf(Throwable $failure): ?TransactionAttemptSettlementDTO
    {
        $settlement = $this->settlement();

        return $settlement !== null && $this->first === $failure ? $settlement : null;
    }

    private function __clone() {}

    /**
     * @return array<array-key, mixed>
     *
     * @throws TransactionLifecycleException Always. A root is bound to a live connection and its owner.
     */
    public function __serialize(): array
    {
        throw new TransactionLifecycleException('A bound matched mutation transaction cannot be serialized.');
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws TransactionLifecycleException Always, without reading any serialized field.
     */
    public function __unserialize(array $data): void
    {
        throw new TransactionLifecycleException('A bound matched mutation transaction cannot be restored from serialized data.');
    }
}
