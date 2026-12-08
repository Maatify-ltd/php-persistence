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
 * Unreleased, absent from 1.1.0. Obtain it only from {@see PdoMatchedMutationOwner::newTransaction()}; it has no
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
 * is pending. A known pre-admission refusal publishes NotAdmitted ownership and a NotStarted outcome, sends no
 * transaction control and hands back only its own lease.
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

    /** @var array{TransactionAttemptSettlementDTO, ?Throwable}|null The engine's pre-handback terminal proof; memory only, never public. */
    private ?array $proof = null;

    private function __construct(MatchedMutationOwnerRegistration $registration, PdoMatchedMutationOwner $owner)
    {
        $this->registration = $registration;
        $this->owner = $owner;
    }

    /**
     * Runs the callback once inside the root transaction and returns its result unchanged after the confirmed
     * COMMIT and the authentic handoff of this root's own lease.
     *
     * @template TResult
     *
     * @param callable(PdoMatchedMutationOwner): TResult $work Receives the issuing owner exactly once. Transactional work only.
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

            throw $gone;
        }
        // A known refusal is raised here, in a frame without the PDO, and touches no lease or retirement of anyone.
        $lease = TransactionConnectionClaim::tryAcquireLease($pdo, $registration);
        if ($lease === null) {
            $refused = new InvalidTransactionConfigurationException('The connection is already claimed, retired or registered to another owner.');
            $this->first = $refused;
            $execution->refuse($refused);

            throw $refused;
        }

        $gate = static fn(): bool => TransactionConnectionClaim::isRootGateOpen($pdo, $lease);
        $guarded = $registration->guardedNonStrict;
        $admission = new MatchedMutationAdmissionRecord();
        $seam = new MatchedMutationRootSeam(
            static function () use ($pdo, $gate, $guarded, $admission): ?string {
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
                );
            },
            static fn(): bool => TransactionConnectionClaim::enterRootCallback($pdo, $lease),
            static function () use ($pdo, $lease): void {
                TransactionConnectionClaim::leaveRootCallback($pdo, $lease);
            },
            $gate,
            static fn(): ?Throwable => TransactionConnectionClaim::stopCause($pdo),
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

        return $execution->root(
            new TransactionAttemptConnection($pdo, $gate),
            static fn(): mixed => $work($owner),
            $seam,
        );
    }

    /**
     * Memory-gated qualified admission on the shared matched driver. Returns the session id of a proven idle,
     * eligible connection, or null for a known refusal; a probe that cannot be proven throws.
     *
     * A failure the library itself detected or reported by return value while proving admission leaves as a
     * {@see TransactionExecutionException}, with the facts proven at that exact call under current authority. A
     * Throwable of an external call, or any other Throwable, leaves as the exact object, never relabelled.
     *
     * @param bool $exactClass Whether the connection is exactly PDO or Pdo\Mysql.
     * @param \Closure(int): mixed $read The gated attribute read of the eligibility predicate.
     * @param \Closure(): mixed $mode Reads the error mode, a driver call made only after the gate answered.
     * @param \Closure(): bool $gate
     * @param MatchedMutationAdmissionRecord $admission Receives the exact failure and its proven facts for the engine.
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
    ): ?string {
        try {
            return self::qualify($exactClass, $read, $mode, $driver, $gate, $guarded, $recorder);
        } catch (Throwable $failure) {
            $source = $recorder->sourceOf($failure);
            $out = $source === MatchedFailureSource::LibraryDetected || $source === MatchedFailureSource::DriverReturnedFailure
                ? new TransactionExecutionException('The bound transaction admission could not be confirmed.', previous: $failure)
                : $failure;
            $admission->note($out, $recorder->factsOf($failure));

            throw $out;
        }
    }

    /**
     * @param \Closure(int): mixed $read
     * @param \Closure(): mixed $mode
     * @param \Closure(): bool $gate
     */
    private static function qualify(bool $exactClass, \Closure $read, \Closure $mode, MatchedMutationDriver $driver, \Closure $gate, bool $guarded, MatchedMutationFailureRecorder $recorder): ?string
    {
        if (! MatchedMutationDriver::eligibleThrough($exactClass, $read)) {
            return null;
        }
        if (! $gate()) {
            throw new TransactionExecutionException('The bound transaction authority is no longer current.');
        }
        if (! in_array($mode(), [PDO::ERRMODE_SILENT, PDO::ERRMODE_WARNING, PDO::ERRMODE_EXCEPTION], true)) {
            return null;
        }
        $prior = $driver->activityHint();
        [$session, $active] = $driver->inspect(MatchedStage::Probe, $guarded);
        if ($prior !== $active) {
            $drift = new MatchedMutationExecutionException('The transaction state changed while the bound transaction was admitted.', MatchedStage::Probe);
            $recorder->record($drift, MatchedFailureSource::LibraryDetected, MatchedFailureSite::AdmissionEligibility);

            throw $drift;
        }
        $modes = explode(',', $session['sqlMode']);
        $strict = in_array('STRICT_TRANS_TABLES', $modes, true) || in_array('STRICT_ALL_TABLES', $modes, true);
        if ($active
            || $session['autocommit'] !== 1
            || ! in_array($session['isolation'], ['READ-COMMITTED', 'REPEATABLE-READ'], true)
            || (! $strict && ! $guarded)
            || $session['readOnly'] !== 0
            || $session['foreignKeys'] !== 1
            || $session['uniqueChecks'] !== 1
        ) {
            return null;
        }

        return $session['id'];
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
     * Null before and during the call, then the one immutable receipt of this root, without I/O. It describes only
     * this root and the PDO it used, and grants no recovery or reuse authority. Read it, and act on its host action,
     * before any further SQL on the PDO.
     */
    public function settlement(): ?TransactionAttemptSettlementDTO
    {
        return $this->execution?->settlement();
    }

    /**
     * The same terminal receipt of this root, only for the exact first Throwable of its first completed
     * invocation: including a known first-invocation admission refusal, or the exact translated or wrapped object
     * that escaped its callback. Before or during that invocation, for a later repeat or reentry refusal, for a
     * different or foreign object (including a later wrapper or translation of the first), or when no first failure
     * exists, it returns null. Memory only, historical, never authority; it remains readable after the lease ended,
     * the connection was retired or the root was collected.
     */
    public function failureOf(Throwable $failure): ?TransactionAttemptSettlementDTO
    {
        $settlement = $this->execution?->settlement();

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
