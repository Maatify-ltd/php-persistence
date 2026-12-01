<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Closure;
use LogicException;
use Maatify\PhpPersistence\Transaction\Command\TransactionDecisionCommand;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptConnectionObservationEnum as Observation;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum as HostAction;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum as Operation;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use PDOStatement;
use Throwable;

/**
 * Runs one Host callback in a transaction on the Host's PDO and publishes a
 * terminal settlement receipt. One instance runs once.
 *
 * Admission requires an exact native PDO or Pdo\Mysql object with the mysql
 * driver, exception error mode, the default statement class and a
 * non-persistent connection. The Host keeps ownership of the connection and
 * provides serialized use for this call only. In the owned path it attests
 * that no next-transaction setting or other pending session effect is
 * present. Every database effect to be settled is transactional. The callback
 * runs no DDL or other implicit commit, never ends the transaction or
 * touches the attempt's savepoints, does not continue after
 * swallowing a transaction loss, and leaves no open cursor. These conditions
 * are the Host's obligations; this class does not enforce them against a
 * Host that breaks them.
 *
 * An idle session with server autocommit gets one owned transaction with a
 * witness savepoint, ended explicitly without chain or release. An active
 * session gets an operation savepoint inside the Host transaction, which the
 * attempt never ends. An idle session with server autocommit off is refused.
 * A failure never falls back to another path, and nothing is retried.
 */
final class PdoTransactionAttempt
{
    private const COMMIT = 'COMMIT AND NO CHAIN NO RELEASE';
    private const ROLLBACK = 'ROLLBACK AND NO CHAIN NO RELEASE';

    private bool $started = false;

    private ?TransactionAttemptSettlementDTO $settlement = null;

    /** Construction performs no I/O. */
    public function __construct() {}

    /**
     * Runs the callback once and returns its result unchanged, including
     * false, null and a TransactionDecisionCommand, after the work is
     * committed, or kept pending in the Host transaction, and confirmed.
     *
     * The attempt is consumed before any driver call, and the PDO argument is
     * dropped from this frame before any library exception is created. The
     * original driver, callback or library Throwable escapes unchanged. After
     * an exception the Host acts on the receipt's hostAction before any
     * further SQL on the same PDO: RESOLVE_HOST_SCOPE means the same session
     * was observed and the Host resolves its own transaction scope;
     * STOP_AND_RECONCILE_CONNECTION means no further SQL on that PDO until the
     * Host reconciles or retires it. Never replay the work automatically.
     * Earlier Host work is never promised to survive an uncertain failure: a
     * lost transaction says nothing about how it ended, and an end whose reply
     * was lost is never followed by a second or blind end.
     *
     * @template TResult
     *
     * @param PDO $pdo The Host's connection. The Host keeps ownership and serializes its use during this call.
     * @param callable(): TResult $callback The transactional work. It must not end the transaction.
     *
     * @return TResult
     *
     * @throws LogicException When this attempt already started. No I/O is made and the receipt is not replaced.
     * @throws InvalidTransactionConfigurationException When the PDO or its observed state is ineligible.
     * @throws TransactionExecutionException When the library cannot confirm a session, savepoint or transaction control.
     */
    public function run(PDO $pdo, callable $callback): mixed
    {
        if ($this->started) {
            // A repeated or reentrant call never keeps the driver in this frame's trace.
            unset($pdo);

            throw new LogicException('A transaction attempt can only run once.');
        }
        $this->started = true;
        // Library frames below carry the holder, never the driver.
        $connection = new TransactionAttemptConnection($pdo);
        unset($pdo);

        return $this->attempt($connection, $callback, false);
    }

    /**
     * Runs the callback once and settles the explicit decision it returns:
     * apply commits the owned transaction, or keeps the work pending in the
     * Host transaction; discard rolls back the owned transaction, or undoes
     * the work to the operation savepoint. Returns the command payload
     * unchanged after the requested effect is confirmed. Any other return
     * value is a failure: the work is rolled back or undone where that can
     * be confirmed, and nothing is committed.
     *
     * Lifecycle, exception and Host action rules are those of run().
     *
     * @template TPayload
     *
     * @param PDO $pdo The Host's connection. The Host keeps ownership and serializes its use during this call.
     * @param callable(): TransactionDecisionCommand<TPayload> $callback The transactional work. It must return a TransactionDecisionCommand; any other value is a failure.
     *
     * @return TPayload The command payload, unchanged.
     *
     * @throws LogicException When this attempt already started. No I/O is made and the receipt is not replaced.
     * @throws InvalidTransactionConfigurationException When the PDO or its observed state is ineligible.
     * @throws TransactionExecutionException When the callback returns no command, or the library cannot confirm a session, savepoint or transaction control.
     */
    public function runWithDecision(PDO $pdo, callable $callback): mixed
    {
        if ($this->started) {
            unset($pdo);

            throw new LogicException('A transaction attempt can only run once.');
        }
        $this->started = true;
        $connection = new TransactionAttemptConnection($pdo);
        unset($pdo);

        return $this->attempt($connection, $callback, true);
    }

    /** Null before and during the attempt, then the same immutable receipt without I/O. */
    public function settlement(): ?TransactionAttemptSettlementDTO
    {
        return $this->settlement;
    }

    private function __clone() {}

    /**
     * @return array<array-key, mixed>
     *
     * @throws LogicException Always. An attempt is bound to one call on a live connection.
     */
    public function __serialize(): array
    {
        throw new LogicException('A transaction attempt cannot be serialized.');
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws LogicException Always.
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A transaction attempt cannot be restored from serialized data.');
    }

    private function attempt(TransactionAttemptConnection $connection, callable $callback, bool $decision): mixed
    {
        $evidence = new TransactionAttemptEvidence();

        try {
            return $this->execute($connection, $callback, $decision, $evidence);
        } finally {
            $this->settlement = $evidence->settle();
        }
    }

    private function execute(TransactionAttemptConnection $connection, callable $callback, bool $decision, TransactionAttemptEvidence $evidence): mixed
    {
        $evidence->enter(Stage::Admission);
        try {
            $eligible = $this->isEligible($connection);
        } catch (Throwable $failure) {
            $evidence->failed($failure);
            $evidence->finish(Observation::NotObserved, HostAction::None);

            throw $failure;
        }
        if (! $eligible) {
            $failure = new InvalidTransactionConfigurationException('The connection does not qualify for a transaction attempt.');
            $evidence->failed($failure);
            $evidence->finish(Observation::NotObserved, HostAction::None);

            throw $failure;
        }

        $evidence->enter(Stage::Preflight);
        try {
            $activeBefore = $connection->inTransaction();
            [$session, $autocommit] = $this->sessionSettings($connection);
            $activeAfter = $connection->inTransaction();
        } catch (Throwable $failure) {
            $evidence->failed($failure, $connection->failureFacts());
            $evidence->finish(Observation::Unconfirmed, HostAction::StopAndReconcileConnection);

            throw $failure;
        }

        $observed = $activeAfter ? Observation::ActiveObserved : Observation::IdleObserved;
        if ($activeBefore !== $activeAfter) {
            // A refreshed driver state is a disagreement, never an admission.
            $failure = new TransactionExecutionException('The connection state changed during the transaction attempt preflight.');
            $evidence->failed($failure);
            $evidence->finish($observed, HostAction::ResolveHostScope);

            throw $failure;
        }
        if ($activeAfter) {
            return $this->runInHostTransaction($connection, $callback, $decision, $evidence, $session);
        }
        if (! $autocommit) {
            $failure = new InvalidTransactionConfigurationException('A transaction attempt requires server autocommit or an active Host transaction.');
            $evidence->failed($failure);
            $evidence->finish($observed, HostAction::None);

            throw $failure;
        }

        return $this->runOwned($connection, $callback, $decision, $evidence, $session);
    }

    /**
     * BEGIN, confirm the same active session, open the witness savepoint, run
     * the callback, confirm the same active session, release the witness,
     * COMMIT or ROLLBACK explicitly and confirm the same idle session. An
     * unconfirmed step never leads to a blind end.
     */
    private function runOwned(
        TransactionAttemptConnection $connection,
        callable $callback,
        bool $decision,
        TransactionAttemptEvidence $evidence,
        string $session,
    ): mixed {
        $evidence->own(Ownership::Owned);

        $evidence->enter(Stage::Begin);
        $evidence->startSent();
        $this->step($connection, $evidence, fn() => $this->control($connection, ProtectedTransactionDriver::START));

        $evidence->enter(Stage::ConfirmStart);
        $this->step($connection, $evidence, fn() => $this->requireSession($connection, $evidence, $session, true));

        $evidence->enter(Stage::OpenSavepoint);
        $witness = null;
        $this->step($connection, $evidence, function () use ($connection, &$witness): void {
            $witness = SavepointScope::open($connection, $this->dispatcher($connection));
        });
        if (! $witness instanceof SavepointScope) {
            throw new LogicException('The witness savepoint was not opened.');
        }

        [$apply, $payload] = $this->invoke($connection, $callback, $decision, $evidence, function () use ($connection, $evidence, $session, $witness): void {
            $this->rollBackOwnedAfterFailure($connection, $evidence, $session, $witness);
        });

        $evidence->enter(Stage::ConfirmBeforeEnd);
        $this->step($connection, $evidence, fn() => $this->requireSession($connection, $evidence, $session, true));

        $evidence->enter(Stage::WitnessRelease);
        $this->step($connection, $evidence, static fn() => $witness->releaseStrict());

        $evidence->enter($apply ? Stage::Commit : Stage::Rollback);
        $this->step($connection, $evidence, fn() => $this->control($connection, $apply ? self::COMMIT : self::ROLLBACK));
        $evidence->ended(
            $apply ? Transaction::Committed : Transaction::RolledBack,
            $apply ? Operation::Committed : Operation::RolledBack,
        );

        $evidence->enter(Stage::ConfirmAfterEnd);
        $this->step($connection, $evidence, fn() => $this->requireSession($connection, $evidence, $session, false));
        $evidence->finish(Observation::IdleObserved, HostAction::None);

        return $payload;
    }

    /**
     * Opens an operation savepoint inside the active Host transaction, confirms
     * the same active session, runs the callback, then releases the savepoint
     * (apply) or rolls back to it and releases it (discard or failure), and
     * confirms the same active session. The Host transaction is never ended.
     */
    private function runInHostTransaction(
        TransactionAttemptConnection $connection,
        callable $callback,
        bool $decision,
        TransactionAttemptEvidence $evidence,
        string $session,
    ): mixed {
        $evidence->own(Ownership::HostSavepoint);

        $evidence->enter(Stage::OpenSavepoint);
        try {
            $scope = SavepointScope::open($connection, $this->dispatcher($connection));
        } catch (Throwable $failure) {
            // The savepoint may exist inside the Host transaction; it cannot be settled safely.
            $evidence->failed($failure, $connection->failureFacts());
            $evidence->cleanupUnresolved();
            $evidence->finish(Observation::Unconfirmed, HostAction::StopAndReconcileConnection);

            throw $failure;
        }

        $evidence->enter(Stage::ConfirmStart);
        $this->hostStep($connection, $evidence, $session, fn() => $this->requireSession($connection, $evidence, $session, true), false);

        [$apply, $payload] = $this->invoke($connection, $callback, $decision, $evidence, function () use ($connection, $evidence, $session, $scope): void {
            $this->undoHostAfterFailure($connection, $evidence, $session, $scope);
        });

        if ($apply) {
            $evidence->enter(Stage::ReleaseSavepoint);
            // No blind undo after an unacknowledged release: the Host resolves its scope.
            $this->hostStep($connection, $evidence, $session, static fn() => $scope->releaseStrict(), true);
        } else {
            $evidence->enter(Stage::RollbackToSavepoint);
            $this->hostStep($connection, $evidence, $session, static fn() => $scope->rollbackStrict(), true);
            $evidence->undone();
            $evidence->enter(Stage::ReleaseSavepoint);
            $this->hostStep($connection, $evidence, $session, static fn() => $scope->releaseStrict(), true);
        }

        $evidence->enter(Stage::ConfirmAfterEnd);
        $this->hostStep($connection, $evidence, $session, fn() => $this->requireSession($connection, $evidence, $session, true), false);
        $evidence->pendingHost($apply);
        $evidence->finish(Observation::ActiveObserved, HostAction::None);

        return $payload;
    }

    /**
     * Calls the Host callback once and resolves the decision. On any failure
     * it records the primary failure, runs the path's cleanup, and rethrows
     * the primary failure unchanged.
     *
     * @param Closure(): void $cleanup Never throws.
     * @return array{bool, mixed}
     */
    private function invoke(TransactionAttemptConnection $connection, callable $callback, bool $decision, TransactionAttemptEvidence $evidence, Closure $cleanup): array
    {
        $evidence->enter(Stage::Callback);
        $evidence->callbackStarted();
        try {
            $result = $callback();
            if (! $decision) {
                return [true, $result];
            }
            $evidence->enter(Stage::Decision);
            if (! $result instanceof TransactionDecisionCommand) {
                throw new TransactionExecutionException('The transaction callback must return a TransactionDecisionCommand.');
            }

            return [$result->isApply, $result->payload];
        } catch (Throwable $failure) {
            // The callback's own driver errors carry their errorInfo; nothing is read from the connection.
            $evidence->failed($failure);
            $cleanup();

            throw $failure;
        }
    }

    /**
     * After a callback or decision failure in the owned path: confirm the same
     * active session, release the witness, ROLLBACK explicitly and confirm the
     * same idle session. Any unconfirmed step stops without a blind end.
     * Never throws.
     */
    private function rollBackOwnedAfterFailure(TransactionAttemptConnection $connection, TransactionAttemptEvidence $evidence, string $session, SavepointScope $witness): void
    {
        $stages = [
            [Stage::ConfirmBeforeEnd, fn() => $this->requireSession($connection, $evidence, $session, true)],
            [Stage::WitnessRelease, static fn() => $witness->releaseStrict()],
            [Stage::Rollback, fn() => $this->control($connection, self::ROLLBACK)],
            [Stage::ConfirmAfterEnd, fn() => $this->requireSession($connection, $evidence, $session, false)],
        ];
        foreach ($stages as [$stage, $cleanup]) {
            try {
                $cleanup();
            } catch (Throwable $failure) {
                $evidence->cleanupFailed($stage, $failure, $connection->failureFacts());
                $evidence->finish(
                    $evidence->isLost() ? Observation::IdleObserved : Observation::Unconfirmed,
                    HostAction::StopAndReconcileConnection,
                );

                return;
            }
            if ($stage === Stage::Rollback) {
                $evidence->ended(Transaction::RolledBack, Operation::RolledBack);
            }
        }

        $evidence->cleanupConfirmed();
        $evidence->finish(Observation::IdleObserved, HostAction::None);
    }

    /**
     * After a callback or decision failure in the Host path: ROLLBACK TO the
     * operation savepoint, release it and confirm the same active session.
     * A failed step stops cleanup; the action then depends on a fresh
     * observation of the same session. Never throws.
     */
    private function undoHostAfterFailure(TransactionAttemptConnection $connection, TransactionAttemptEvidence $evidence, string $session, SavepointScope $scope): void
    {
        $stages = [
            [Stage::RollbackToSavepoint, static fn() => $scope->rollbackStrict()],
            [Stage::ReleaseSavepoint, static fn() => $scope->releaseStrict()],
            [Stage::ConfirmAfterEnd, fn() => $this->requireSession($connection, $evidence, $session, true)],
        ];
        foreach ($stages as [$stage, $cleanup]) {
            try {
                $cleanup();
            } catch (Throwable $failure) {
                $evidence->cleanupFailed($stage, $failure, $connection->failureFacts());
                $this->finishHostFailure($connection, $evidence, $session, $stage !== Stage::ConfirmAfterEnd);

                return;
            }
            if ($stage === Stage::RollbackToSavepoint) {
                $evidence->undone();
            }
        }

        $evidence->cleanupConfirmed();
        $evidence->pendingHost(false);
        $evidence->finish(Observation::ActiveObserved, HostAction::None);
    }

    /**
     * Runs one owned-path step. On failure it records the stage and stops: no
     * end is sent for a scope that is not confirmed.
     *
     * @param callable(): void $step
     */
    private function step(TransactionAttemptConnection $connection, TransactionAttemptEvidence $evidence, callable $step): void
    {
        try {
            $step();
        } catch (Throwable $failure) {
            $evidence->failed($failure, $connection->failureFacts());
            $evidence->finish(
                $evidence->isLost() ? Observation::IdleObserved : Observation::Unconfirmed,
                HostAction::StopAndReconcileConnection,
            );

            throw $failure;
        }
    }

    /**
     * Runs one Host-path step. On failure it records the stage, leaves the
     * operation savepoint to the Host, and derives the action from the same
     * session: observed again (optionally by a fresh probe) yields
     * RESOLVE_HOST_SCOPE, anything else STOP_AND_RECONCILE_CONNECTION.
     *
     * @param callable(): void $step
     */
    private function hostStep(TransactionAttemptConnection $connection, TransactionAttemptEvidence $evidence, string $session, callable $step, bool $probe): void
    {
        try {
            $step();
        } catch (Throwable $failure) {
            $evidence->failed($failure, $connection->failureFacts());
            $evidence->cleanupUnresolved();
            $this->finishHostFailure($connection, $evidence, $session, $probe);

            throw $failure;
        }
    }

    /** Records the Host action after a Host-path failure. Never throws. */
    private function finishHostFailure(TransactionAttemptConnection $connection, TransactionAttemptEvidence $evidence, string $session, bool $probe): void
    {
        if ($evidence->isLost()) {
            $evidence->finish(Observation::IdleObserved, HostAction::ResolveHostScope);

            return;
        }
        $active = null;
        if ($probe) {
            try {
                $active = $this->sessionActive($connection, $session);
            } catch (Throwable) {
                $active = null;
            }
        }
        if ($active === null) {
            $evidence->finish(Observation::Unconfirmed, HostAction::StopAndReconcileConnection);

            return;
        }
        if (! $active) {
            $evidence->lost();
        }
        $evidence->finish($active ? Observation::ActiveObserved : Observation::IdleObserved, HostAction::ResolveHostScope);
    }

    /**
     * Confirms the same session in the expected transaction state. The same
     * session confirmed without the transaction it expected is recorded as a
     * lost transaction before the failure is thrown.
     */
    private function requireSession(TransactionAttemptConnection $connection, TransactionAttemptEvidence $evidence, string $session, bool $active): void
    {
        $observed = $this->sessionActive($connection, $session);
        if ($observed === $active) {
            return;
        }
        if ($active) {
            $evidence->lost();

            throw new TransactionExecutionException('The transaction ended before the attempt could settle it.');
        }

        throw new TransactionExecutionException('Could not confirm the transaction attempt session state.');
    }

    /**
     * Confirms the same session with a table-free, released CONNECTION_ID()
     * probe and returns the driver state refreshed by that reply.
     */
    private function sessionActive(TransactionAttemptConnection $connection, string $session): bool
    {
        $rows = $connection->rows('SELECT CONNECTION_ID()');
        if ($rows === null) {
            throw new TransactionExecutionException('Could not inspect the transaction attempt session.');
        }
        $row = $rows[0] ?? null;
        if (count($rows) !== 1 || ! is_array($row) || $this->sessionId($row[0] ?? null) !== $session) {
            throw new TransactionExecutionException('Could not confirm the transaction attempt session.');
        }

        return $connection->inTransaction();
    }

    /** @return array{string, bool} */
    private function sessionSettings(TransactionAttemptConnection $connection): array
    {
        $rows = $connection->rows('SELECT CONNECTION_ID(), @@SESSION.autocommit');
        if ($rows === null) {
            throw new TransactionExecutionException('Could not inspect the transaction attempt session.');
        }
        $row = $rows[0] ?? null;
        if (count($rows) !== 1 || ! is_array($row)) {
            throw new TransactionExecutionException('Could not interpret the transaction attempt session.');
        }
        $session = $this->sessionId($row[0] ?? null);
        $autocommit = $row[1] ?? null;
        if (! in_array($autocommit, [0, 1, '0', '1'], true)) {
            throw new TransactionExecutionException('Could not determine server autocommit status.');
        }

        return [$session, (string) $autocommit === '1'];
    }

    private function sessionId(mixed $id): string
    {
        if ((! is_int($id) && ! is_string($id)) || preg_match('/\A[1-9][0-9]*\z/', (string) $id) !== 1) {
            throw new TransactionExecutionException('Could not identify the transaction attempt session.');
        }

        return (string) $id;
    }

    private function isEligible(TransactionAttemptConnection $connection): bool
    {
        return $connection->isExactNativeClass()
            && $connection->attribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            && $connection->attribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_EXCEPTION
            && $connection->attribute(PDO::ATTR_STATEMENT_CLASS) === [PDOStatement::class]
            && ! $connection->attribute(PDO::ATTR_PERSISTENT);
    }

    /** @return Closure(string): void Strict savepoint dispatch that keeps driver facts. */
    private function dispatcher(TransactionAttemptConnection $connection): Closure
    {
        return function (string $sql) use ($connection): void {
            $this->control($connection, $sql);
        };
    }

    private function control(TransactionAttemptConnection $connection, string $sql): void
    {
        if ($connection->exec($sql) === false) {
            throw new TransactionExecutionException('Transaction attempt control failed.');
        }
    }
}
