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
     * Opts a fresh one-shot identity attempt into original-mode non-strict writes with a counted-diagnostics guard.
     * The integer run() and every strict session retain their published behavior. No connection settings change.
     */
    public static function withGuardedNonStrict(): self
    {
        $attempt = new self();
        $attempt->guardedNonStrict = true;

        return $attempt;
    }

    private ?MatchedMutationSettlementDTO $receipt = null;

    /**
     * Reads one unique key under a lock before issuing at most one UPDATE.
     *
     * @param PDO $pdo Eligible Host PDO. The attempt holds its claim only until confirmed settlement or retirement.
     * @param SafeMatchedMutationPlan $plan Host-reviewed permanent target and allowed columns.
     * @param int $key Positive target key within the supported column and PHP range.
     * @param array<array-key, mixed> $assignments Non-empty exact registered names mapped to int, string, bool or null.
     * @param MatchedMutationOwnershipEnum $ownership Explicit transaction authority. JoinHost never ends the outer transaction.
     *
     * @return bool True for an accepted UPDATE of a matched row, including a no-op. False for a confirmed absence and settled window.
     *
     * @throws LogicException If this attempt was already started.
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
        if ($this->started) {
            throw new LogicException('A matched mutation attempt can only be started once.');
        }
        $this->started = true;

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
     * that sends outer cleanup after a retirement.
     *
     * @param PDO $pdo Eligible Host PDO. The attempt holds its claim only until confirmed settlement or retirement.
     * @param SafeMatchedIdentityMutationPlan $plan Host-reviewed permanent target, identity domains and allowed columns.
     * @param int|string|array<string, int|string> $identity One value for a single-column plan, or the exact column name => value map in any order. Mixed at runtime so that a bool, float, null or object is refused, never coerced.
     * @param array<array-key, mixed> $assignments Non-empty exact registered names mapped to int, string, bool or null.
     * @param MatchedMutationOwnershipEnum|null $ownership Null selects Owned or JoinHost from the proven state. An explicit mode that does not match the state is refused, and there is never a fallback.
     *
     * @return bool True for an accepted UPDATE of a matched row, including a no-op. False for a confirmed absence and settled window.
     *
     * @throws LogicException If this attempt was already started by either entry point.
     * @throws InvalidTransactionConfigurationException If the connection, identity, assignment or ownership precondition is ineligible.
     * @throws MatchedMutationExecutionException For an unacknowledged driver return or unconfirmed execution or settlement.
     * @throws Throwable The first driver or Host throwable is preserved unchanged.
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
        if ($this->started) {
            throw new LogicException('A matched mutation attempt can only be started once.');
        }
        $this->started = true;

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

    /** Returns the same terminal receipt without I/O, or null before and during the attempt. */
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
