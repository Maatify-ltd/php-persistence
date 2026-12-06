<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use LogicException;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use PDO;
use PDOStatement;
use Pdo\Mysql;
use SensitiveParameter;
use Throwable;

/**
 * Performs one bounded matched UPDATE on an eligible Host PDO and records its settlement.
 *
 * The Host supplies an exclusively usable non-persistent pdo_mysql connection
 * with a default statement class and multi-statements disabled at construction.
 * The integer-key run() also requires native prepares and buffered results;
 * runByIdentity() admits every native or emulated and buffered or unbuffered
 * combination. It attests the effective RC/RR
 * read-write mode, strict SQL (unless the identity-only factory opts in),
 * normal uniqueness and foreign-key enforcement,
 * and the absence of pending session effects, alias activity and reconnect.
 * With JoinHost it owns an already-started explicit transaction and all outer
 * settlement. When the receipt requires discard, the Host stops using every
 * alias before any cleanup, fallback or replay on its side.
 */
final class PdoSafeMatchedMutationAttempt
{
    private bool $started = false;
    private bool $guardedNonStrict = false;
    /**
     * Instance-local lifecycle policy. A value restored from a published 1.0.0 or 1.1.0 payload, which has no such
     * field, keeps this class default and therefore the legacy native refusal. Never reset by any method. A set
     * guardedNonStrict also selects the corrected refusal (see consume()), whatever this field holds.
     */
    private bool $lifecycleFailures = false;

    /**
     * Marks the published default construction, which keeps the native LogicException repeat refusal.
     *
     * Construction performs no work and changes no state; an explicit repeated call is a no-op and never revives a
     * consumed attempt. Only this default construction and its legacy lifecycle refusal are deprecated (DEP-002).
     * run(), runByIdentity(), settlement(), the receipt, the plans and the eligibility rules are not. The two
     * factories of this class allocate through this constructor only as a no-op and select their corrected policy
     * before the object is exposed (Public Contract Evolution §7 bounded internal allocation); that is no
     * recommendation to use the legacy profile.
     *
     * @deprecated Unreleased (DEP-002): use {@see self::withLifecycleFailures()} for the package lifecycle
     *             refusal {@see TransactionLifecycleException}. The default instance stays supported with its published
     *             LogicException behavior and is neither removed nor warned about at runtime in a minor or patch release.
     */
    public function __construct() {}

    /**
     * Creates a fresh strict-policy one-shot attempt, absent from 1.1.0, whose lifecycle refusal is package-owned.
     *
     * Same admission, strict-only eligibility, defaults, result and receipt as the default instance for both run() and
     * runByIdentity(); only the refusal of an already started attempt differs. That refusal is
     * {@see TransactionLifecycleException}, raised before validation, claim, driver access or any I/O, from a shared
     * state across both entry points, and it never replaces the first receipt or the first failure. An external
     * Throwable of any type, even a TransactionLifecycleException, is never reclassified by its type: the origin of
     * the throw, not the caught type, makes it a lifecycle refusal created by this class.
     *
     * The receipt and the Host action it names belong only to the first attempted invocation and the PDO that
     * invocation used. A refused repeated or reentrant call may carry another PDO; that PDO is never covered by the
     * receipt (which stays the original one, null while the original call is still running) and nothing here grants
     * recovery or reuse authority for it, for a clone or for a restored receipt. A fresh ordinary clone is an
     * independent new attempt, not a way to reset a consumed object. "Before validation" means before this library's
     * validation, claim and driver access; PHP's own argument type checks happen first.
     *
     * The policy lives in the instance, survives clone and a supported serialize/unserialize round trip, and is
     * never inferred, reset or widened.
     */
    public static function withLifecycleFailures(): self
    {
        $attempt = new self();
        $attempt->lifecycleFailures = true;

        return $attempt;
    }

    /**
     * Creates a fresh one-shot attempt with the Unreleased identity-only non-strict opt-in, absent from 1.1.0.
     *
     * Only runByIdentity() may admit an otherwise eligible non-strict session. A matched UPDATE requires zero
     * counted execution diagnostics and confirmed settlement. Legitimate counted warnings or notes can fail;
     * zero is neither a lossless-storage proof nor strict-mode equivalence. No connection settings change.
     * The integer run() and eligible strict calls retain their established admission and execution behavior.
     *
     * This profile also uses the package lifecycle refusal {@see TransactionLifecycleException} for both entry points,
     * like withLifecycleFailures(). It was unpublished, so this is an explicit amendment of its earlier native refusal
     * (DEC-049, which supersedes DEC-047, amends its one-shot lifecycle clause). Default instances keep the native LogicException.
     *
     * On that guarded identity call, library-detected nonzero/malformed diagnostic counts or an unacknowledged
     * diagnostic return use MatchedMutationExecutionException at Update. A count alone invents no SQLSTATE
     * or driver code. When the first failure is a genuine driver/Host Throwable, it escapes unchanged; cleanup never replaces it.
     * Read the call's settlement() before any later SQL; this factory itself performs no connection work.
     */
    public static function withGuardedNonStrict(): self
    {
        $attempt = new self();
        $attempt->guardedNonStrict = true;
        $attempt->lifecycleFailures = true;

        return $attempt;
    }

    private ?MatchedMutationSettlementDTO $receipt = null;

    /**
     * Reads one unique key under a lock before issuing at most one UPDATE.
     *
     * A refused repeated or reentrant call never touches its PDO, and settlement() keeps describing only the first
     * invocation and the PDO it used (null while that call still runs); take no recovery or reuse authority from it
     * for any other PDO. An external Throwable keeps its type and identity, even a TransactionLifecycleException.
     *
     * @param PDO $pdo Eligible Host PDO. The attempt holds its claim only until confirmed settlement or retirement.
     * @param SafeMatchedMutationPlan $plan Host-reviewed permanent target and allowed columns.
     * @param int $key Positive target key within the supported column and PHP range.
     * @param array<array-key, mixed> $assignments Non-empty exact registered names mapped to int, string, bool or null.
     * @param MatchedMutationOwnershipEnum $ownership Explicit transaction authority. JoinHost never ends the outer transaction.
     *
     * @return bool True for an accepted UPDATE of a matched row, including a no-op. False for a confirmed absence and settled window.
     *
     * @throws LogicException If this default attempt was already started (the published legacy refusal).
     * @throws TransactionLifecycleException If an attempt created by withLifecycleFailures() or withGuardedNonStrict() was already started.
     * @throws InvalidTransactionConfigurationException If the connection, key, assignment or ownership precondition is ineligible.
     * @throws MatchedMutationExecutionException For an unacknowledged driver return or unconfirmed execution or settlement.
     * @throws Throwable The first driver or Host throwable is preserved unchanged.
     */
    public function run(
        #[SensitiveParameter]
        PDO $pdo,
        SafeMatchedMutationPlan $plan,
        int $key,
        #[SensitiveParameter]
        array $assignments,
        MatchedMutationOwnershipEnum $ownership,
    ): bool {
        $this->consume();

        $execution = null;
        $claimed = false;
        try {
            if ($key < 1) {
                throw new InvalidTransactionConfigurationException('The matched mutation key must be positive.');
            }
            $values = $plan->validateAssignments($assignments);
            if (TransactionConnectionClaim::exists($pdo)) {
                throw new InvalidTransactionConfigurationException('The connection is already claimed or retired.');
            }
            TransactionConnectionClaim::acquire($pdo);
            $claimed = true;
            self::requireEligibleDriver($pdo);
            $execution = new MatchedMutationExecution($pdo);

            return $execution->run($plan, $key, $values, $ownership);
        } finally {
            $this->receipt = $execution?->settlement()
                ?? new MatchedMutationSettlementDTO(Effect::NotRun, Transaction::NotObserved, Disposition::NoAccess, Stage::Admission, null, null);
            if ($claimed && $this->receipt->disposition !== Disposition::DiscardRequired) {
                TransactionConnectionClaim::release($pdo);
            }
        }
    }

    /**
     * Reads one complete unique identity under a lock before issuing at most one UPDATE.
     *
     * Register the trusted plan once, then pass only the identity and the changed values. An omitted
     * ownership selects the path from the proven transaction state: an idle session with autocommit
     * enabled is Owned, an active Host transaction is JoinHost. In JoinHost a true result is pending in
     * the Host's transaction, not durable. After a return or throw, read settlement() before any other
     * SQL on the PDO and take the Host action its disposition names. Never wrap this call in a runner
     * that sends outer cleanup after a retirement. The receipt and that Host action belong only to the first
     * invocation and the PDO it used: a refused repeated or reentrant call, possibly with another PDO, never touches
     * it, leaves settlement() unchanged (null while the first call still runs) and grants no recovery or reuse
     * authority for that PDO, for a clone or for a restored receipt. An external Throwable, even a
     * TransactionLifecycleException, escapes unchanged.
     *
     * Unreleased: withGuardedNonStrict() opts this entry point alone into otherwise eligible non-strict
     * sessions. A matched UPDATE requires zero counted execution diagnostics and confirmed settlement;
     * legitimate counted diagnostics can fail, and zero proves neither lossless storage nor strict equivalence.
     * Default/legacy admission and eligible strict execution are unchanged; no Host settings are changed.
     *
     * @param PDO $pdo Eligible Host PDO. The attempt holds its claim only until confirmed settlement or retirement.
     * @param SafeMatchedIdentityMutationPlan $plan Host-reviewed permanent target, identity domains and allowed columns.
     * @param int|string|array<string, int|string> $identity One value for a single-column plan, or the exact column name => value map in any order. Mixed at runtime so that a bool, float, null or object is refused, never coerced.
     * @param array<array-key, mixed> $assignments Non-empty exact registered names mapped to int, string, bool or null.
     * @param MatchedMutationOwnershipEnum|null $ownership Null selects Owned or JoinHost from the proven state. An explicit mode that does not match the state is refused, and there is never a fallback.
     *
     * @return bool True for an accepted UPDATE of a matched row, including a no-op. False for a confirmed absence and settled window.
     *
     * @throws LogicException If this default attempt was already started by either entry point (the published legacy refusal).
     * @throws TransactionLifecycleException If an attempt created by withLifecycleFailures() or withGuardedNonStrict() was already started by either entry point.
     * @throws InvalidTransactionConfigurationException If the connection, identity, assignment or ownership precondition is ineligible.
     * @throws MatchedMutationExecutionException For an unacknowledged driver return or unconfirmed execution/settlement;
     *     the Unreleased guarded non-strict path also rejects a nonzero/malformed diagnostic count or an
     *     unacknowledged diagnostic return at Update. A counted refusal alone has no SQLSTATE or driver code.
     * @throws Throwable When the first failure is a genuine driver/Host Throwable, it escapes unchanged; later cleanup never replaces it.
     */
    public function runByIdentity(
        #[SensitiveParameter]
        PDO $pdo,
        SafeMatchedIdentityMutationPlan $plan,
        #[SensitiveParameter]
        mixed $identity,
        #[SensitiveParameter]
        array $assignments,
        ?MatchedMutationOwnershipEnum $ownership = null,
    ): bool {
        $this->consume();

        $execution = null;
        $claimed = false;
        try {
            $values = $plan->normalizeIdentity($identity);
            $assigned = $plan->validateAssignments($assignments);
            if (TransactionConnectionClaim::exists($pdo)) {
                throw new InvalidTransactionConfigurationException('The connection is already claimed or retired.');
            }
            TransactionConnectionClaim::acquire($pdo);
            $claimed = true;
            self::requireEligibleDriver($pdo, false);
            $execution = new MatchedMutationExecution($pdo);

            return $execution->runTarget(MatchedMutationTarget::identity($plan, $values), $assigned, $ownership, $this->guardedNonStrict);
        } finally {
            $this->receipt = $execution?->settlement()
                ?? new MatchedMutationSettlementDTO(Effect::NotRun, Transaction::NotObserved, Disposition::NoAccess, Stage::Admission, null, null);
            if ($claimed && $this->receipt->disposition !== Disposition::DiscardRequired) {
                TransactionConnectionClaim::release($pdo);
            }
        }
    }

    /** Claims the shared one-shot state before library validation or I/O; the refusal type is the instance policy. */
    private function consume(): void
    {
        if ($this->started) {
            // The corrected refusal is selected by either flag, so a guarded instance restored from an intermediate
            // pre-U2 candidate (guardedNonStrict set, no lifecycleFailures field) still refuses with the package type.
            throw $this->lifecycleFailures || $this->guardedNonStrict
                ? new TransactionLifecycleException('A matched mutation attempt can only be started once.')
                : new LogicException('A matched mutation attempt can only be started once.');
        }
        $this->started = true;
    }

    /**
     * Returns the same terminal receipt without I/O, or null before and during the attempt.
     *
     * It describes only the first attempted invocation and the PDO that invocation used. A later refused call, which
     * may carry another PDO, neither changes it nor is covered by it, and it grants no recovery or reuse authority
     * over any other PDO.
     */
    public function settlement(): ?MatchedMutationSettlementDTO
    {
        return $this->receipt;
    }

    /**
     * @param bool $legacy The published integer path keeps its native buffered requirement. The identity path admits
     *                     every native or emulated and buffered or unbuffered combination.
     */
    private static function requireEligibleDriver(#[SensitiveParameter] PDO $pdo, bool $legacy = true): void
    {
        if (($pdo::class !== PDO::class && $pdo::class !== Mysql::class)
            || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $pdo->getAttribute(PDO::ATTR_PERSISTENT)
            || $pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS) !== [PDOStatement::class]
            || ($legacy && ($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES) || !$pdo->getAttribute(Mysql::ATTR_USE_BUFFERED_QUERY)))
        ) {
            throw new InvalidTransactionConfigurationException($legacy
                ? 'An eligible native buffered pdo_mysql connection is required.'
                : 'An eligible non-persistent pdo_mysql connection with the default statement class is required.');
        }
    }
}
