<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Closure;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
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
