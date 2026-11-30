<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Repository;

use LogicException;
use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\DTO\PageReadSettlementDTO;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConnectionObservationEnum as Observation;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConsistencyEnum as Consistency;
use Maatify\PhpPersistence\Pagination\Enum\PageReadFailureStageEnum as Stage;
use Maatify\PhpPersistence\Pagination\Enum\PageReadHostActionEnum as HostAction;
use Maatify\PhpPersistence\Pagination\Enum\PageReadPolicyEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadScopeEnum as Scope;
use Maatify\PhpPersistence\Pagination\Enum\PageReadTransactionOutcomeEnum as Outcome;
use Maatify\PhpPersistence\Pagination\Exception\InvalidPaginationQueryException;
use Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException;
use PDO;
use PDOStatement;
use Throwable;

/**
 * Reads one page on the Host's PDO with an explicit consistency policy and a
 * terminal settlement receipt. One instance runs once.
 *
 * Admission requires an exact native PDO or Pdo\Mysql object with the mysql
 * driver, exception error mode, the default statement class and a
 * non-persistent connection. The Host keeps ownership of the connection and
 * provides serialized use for this call only. In the owned path it attests that
 * no next-transaction setting is pending. Queries are trusted, single-statement,
 * non-locking InnoDB reads without side effects, and the mapper does not use
 * the same PDO. These conditions are the Host's obligations; this class does
 * not enforce them against a Host that breaks them.
 *
 * An idle session with server autocommit gets one owned read-only REPEATABLE
 * READ transaction. An active or autocommit-off session is refused by default,
 * or read in the Host-managed state without any transaction control when the
 * Host selects SnapshotOrHostTransaction. A failure never falls back to
 * another path, and no step is retried.
 */
final class PdoPageReadAttempt
{
    private const SET_ISOLATION = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';
    private const START = 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY';
    private const COMMIT = 'COMMIT AND NO CHAIN NO RELEASE';
    private const ROLLBACK = 'ROLLBACK AND NO CHAIN NO RELEASE';

    private bool $started = false;

    private ?PageReadSettlementDTO $settlement = null;

    /**
     * @param PageReadPolicyEnum $policy SnapshotRequired, the default, admits only an idle session with server
     *                                   autocommit and reads it in one owned read-only snapshot. SnapshotOrHostTransaction
     *                                   also reads an active or autocommit-off session in the Host-managed state, without
     *                                   any transaction control and without a single-snapshot guarantee.
     */
    public function __construct(
        private readonly PageReadPolicyEnum $policy = PageReadPolicyEnum::SnapshotRequired,
    ) {}

    /**
     * Returns one page after the required settlement is confirmed.
     *
     * The attempt is consumed before any driver call, and the PDO argument is
     * dropped from this frame before any library exception is created. The
     * original driver, mapper or library Throwable escapes unchanged.
     * Library-detected failures use PaginationExecutionException, and known
     * ineligibility uses InvalidPaginationQueryException. The receipt is
     * available afterwards from settlement(), including after an exception.
     * After an exception the Host acts on its hostAction before any further
     * SQL on the same PDO: RESOLVE_HOST_SCOPE means the same session was
     * observed afterwards and the Host resolves its own scope;
     * STOP_AND_RECONCILE_CONNECTION means the connection must not be reused
     * until the Host reconciles it. No observation authorizes reuse by itself.
     *
     * @template TItem of array<array-key, mixed>|object
     *
     * @param PDO $pdo The Host's connection. The Host keeps ownership and serializes its use during this call.
     * @param callable(array<string, mixed>): TItem $mapper Must not use the same PDO.
     *
     * @return PageResultDTO<TItem>
     *
     * @throws LogicException When this attempt already started. No I/O is made and the receipt is not replaced.
     * @throws InvalidPaginationQueryException When the PDO or its observed state is ineligible for the policy.
     * @throws PaginationExecutionException When the library cannot confirm a read, resource, session or end.
     */
    public function run(
        PDO $pdo,
        PdoPaginationQueryDescriptor $query,
        PageRequest $request,
        PaginationConfig $config,
        callable $mapper,
    ): PageResultDTO {
        if ($this->started) {
            // A repeated or reentrant call never keeps the driver in this frame's trace.
            unset($pdo);

            throw new LogicException('A page read attempt can only run once.');
        }
        $this->started = true;
        // Library frames below carry the holder, never the driver.
        $connection = new PaginationConnection($pdo, true);
        unset($pdo);
        $evidence = new PageReadEvidence();

        try {
            return $this->read($connection, $query, $request, $config, $mapper, $evidence);
        } finally {
            $this->settlement = $evidence->settle();
        }
    }

    /** Null before and during the attempt, then the same immutable receipt without I/O. */
    public function settlement(): ?PageReadSettlementDTO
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
        throw new LogicException('A page read attempt cannot be serialized.');
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws LogicException Always.
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A page read attempt cannot be restored from serialized data.');
    }

    /**
     * @template TItem of array<array-key, mixed>|object
     * @param callable(array<string, mixed>): TItem $mapper
     * @return PageResultDTO<TItem>
     */
    private function read(
        PaginationConnection $connection,
        PdoPaginationQueryDescriptor $query,
        PageRequest $request,
        PaginationConfig $config,
        callable $mapper,
        PageReadEvidence $evidence,
    ): PageResultDTO {
        $evidence->enter(Stage::Admission);
        try {
            $eligible = $this->isEligible($connection);
        } catch (Throwable $failure) {
            $evidence->failed($failure);
            $evidence->finish(Consistency::NotEstablished, Observation::NotObserved, HostAction::None);

            throw $failure;
        }
        if (! $eligible) {
            $failure = new InvalidPaginationQueryException('The connection does not qualify for a page read attempt.');
            $evidence->failed($failure);
            $evidence->finish(Consistency::NotEstablished, Observation::NotObserved, HostAction::None);

            throw $failure;
        }

        $resources = new SnapshotReadResources(static fn(string $message): Throwable => new PaginationExecutionException($message));
        $evidence->enter(Stage::Preflight);
        try {
            $activeBefore = $connection->inTransaction();
            [$session, $autocommit] = $this->sessionSettings($connection, $resources);
            $activeAfter = $connection->inTransaction();
        } catch (Throwable $failure) {
            $this->failedAt($connection, $resources, $evidence, $failure);
            $this->releaseAfterFailure($connection, $resources, $evidence);
            $evidence->finish(Consistency::NotEstablished, Observation::Unconfirmed, HostAction::StopAndReconcileConnection);

            throw $failure;
        }

        $observed = $activeAfter ? Observation::ActiveObserved : Observation::IdleObserved;
        if ($activeBefore !== $activeAfter) {
            // A refreshed driver state is a disagreement, never an idle admission.
            $failure = new PaginationExecutionException('The connection state changed during the page read preflight.');
            $evidence->failed($failure);
            $evidence->finish(Consistency::NotEstablished, $observed, HostAction::ResolveHostScope);

            throw $failure;
        }

        if ($activeAfter || ! $autocommit) {
            if ($this->policy === PageReadPolicyEnum::SnapshotRequired) {
                $failure = new InvalidPaginationQueryException('A single-snapshot page read requires an idle session with server autocommit enabled.');
                $evidence->failed($failure);
                $evidence->finish(Consistency::NotEstablished, $observed, HostAction::None);

                throw $failure;
            }

            return $this->readHostManaged($connection, $query, $request, $config, $mapper, $resources, $evidence, $session, $activeAfter);
        }

        return $this->readOwned($connection, $query, $request, $config, $mapper, $resources, $evidence, $session);
    }

    /**
     * Reads in the Host-managed state. No transaction control is sent on any
     * path. After the cursor is confirmed released, the same session is
     * inspected with a tracked CONNECTION_ID() and the refreshed driver state.
     * A page is returned only with that confirmed observation. An admitted
     * active scope that disappeared is not a normal completion. An idle
     * autocommit-off session may become active through the read itself.
     *
     * After a read failure: an unconfirmed cursor release stops without a
     * probe. Otherwise only a confirmed same-session observation yields
     * RESOLVE_HOST_SCOPE; anything else is STOP_AND_RECONCILE_CONNECTION.
     *
     * @template TItem of array<array-key, mixed>|object
     * @param callable(array<string, mixed>): TItem $mapper
     * @return PageResultDTO<TItem>
     */
    private function readHostManaged(
        PaginationConnection $connection,
        PdoPaginationQueryDescriptor $query,
        PageRequest $request,
        PaginationConfig $config,
        callable $mapper,
        SnapshotReadResources $resources,
        PageReadEvidence $evidence,
        string $session,
        bool $admittedActive,
    ): PageResultDTO {
        $evidence->scope(Scope::HostManaged);
        $evidence->enter(Stage::Read);
        try {
            $page = (new PdoPaginationExecution())->paginateOn($connection, $query, $request, $config, $mapper, $resources);
        } catch (Throwable $failure) {
            $this->failedAt($connection, $resources, $evidence, $failure);
            if (! $this->releaseAfterFailure($connection, $resources, $evidence)) {
                $evidence->finish(Consistency::NotEstablished, Observation::Unconfirmed, HostAction::StopAndReconcileConnection);

                throw $failure;
            }
            $active = $this->observeAfterFailure($connection, $resources, $evidence, $session);
            $evidence->finish(
                Consistency::NotEstablished,
                $active === null ? Observation::Unconfirmed : ($active ? Observation::ActiveObserved : Observation::IdleObserved),
                $active === null ? HostAction::StopAndReconcileConnection : HostAction::ResolveHostScope,
            );

            throw $failure;
        }

        try {
            $active = $this->sessionActive($connection, $resources, $session);
        } catch (Throwable $failure) {
            $this->failedAt($connection, $resources, $evidence, $failure);
            $this->releaseAfterFailure($connection, $resources, $evidence);
            $evidence->finish(Consistency::NotEstablished, Observation::Unconfirmed, HostAction::StopAndReconcileConnection);

            throw $failure;
        }
        if ($admittedActive && ! $active) {
            $failure = new PaginationExecutionException('The Host transaction scope ended during the page read.');
            $evidence->failed($failure);
            $evidence->finish(Consistency::NotEstablished, Observation::IdleObserved, HostAction::ResolveHostScope);

            throw $failure;
        }

        $evidence->finish(Consistency::HostDefined, $active ? Observation::ActiveObserved : Observation::IdleObserved, HostAction::None);

        return $page;
    }

    /**
     * SET next-transaction RR, START a consistent read-only snapshot, confirm the
     * same active session, read, confirm again, COMMIT explicitly and confirm the
     * same idle session. An unconfirmed step never leads to a blind end.
     *
     * @template TItem of array<array-key, mixed>|object
     * @param callable(array<string, mixed>): TItem $mapper
     * @return PageResultDTO<TItem>
     */
    private function readOwned(
        PaginationConnection $connection,
        PdoPaginationQueryDescriptor $query,
        PageRequest $request,
        PaginationConfig $config,
        callable $mapper,
        SnapshotReadResources $resources,
        PageReadEvidence $evidence,
        string $session,
    ): PageResultDTO {
        $evidence->scope(Scope::Owned);

        $evidence->enter(Stage::SetIsolation);
        $this->step($connection, $resources, $evidence, fn() => $this->control($connection, self::SET_ISOLATION));

        $evidence->enter(Stage::Start);
        $evidence->startSent();
        $this->step($connection, $resources, $evidence, fn() => $this->control($connection, self::START));

        $evidence->enter(Stage::ConfirmStart);
        $this->step($connection, $resources, $evidence, fn() => $this->confirmSession($connection, $resources, $session, true));

        $evidence->enter(Stage::Read);
        try {
            $page = (new PdoPaginationExecution())->paginateOn($connection, $query, $request, $config, $mapper, $resources);
        } catch (Throwable $failure) {
            $this->failedAt($connection, $resources, $evidence, $failure);
            $this->rollBackAfterReadFailure($connection, $resources, $evidence, $session);

            throw $failure;
        }

        $evidence->enter(Stage::ConfirmBeforeEnd);
        $this->step($connection, $resources, $evidence, fn() => $this->confirmSession($connection, $resources, $session, true));

        $evidence->enter(Stage::Commit);
        $this->step($connection, $resources, $evidence, fn() => $this->control($connection, self::COMMIT));
        $evidence->acknowledged(Outcome::Committed);

        $evidence->enter(Stage::ConfirmAfterEnd);
        $this->step($connection, $resources, $evidence, fn() => $this->confirmSession($connection, $resources, $session, false));

        $evidence->finish(Consistency::SingleSnapshot, Observation::IdleObserved, HostAction::None);

        return $page;
    }

    /**
     * Runs one owned-path step. On failure it records the stage, attempts only
     * to release an outstanding cursor whose release was not yet attempted,
     * and stops: no end is sent for a scope that is not confirmed.
     *
     * @param callable(): void $step
     */
    private function step(PaginationConnection $connection, SnapshotReadResources $resources, PageReadEvidence $evidence, callable $step): void
    {
        try {
            $step();
        } catch (Throwable $failure) {
            $this->failedAt($connection, $resources, $evidence, $failure);
            $this->releaseAfterFailure($connection, $resources, $evidence);
            $evidence->finish(Consistency::NotEstablished, Observation::Unconfirmed, HostAction::StopAndReconcileConnection);

            throw $failure;
        }
    }

    /**
     * After a read or mapper failure: release the cursor once, confirm the same
     * active session, ROLLBACK explicitly and confirm the same idle session.
     * Any unconfirmed step stops cleanup without a blind end. Never throws.
     */
    private function rollBackAfterReadFailure(
        PaginationConnection $connection,
        SnapshotReadResources $resources,
        PageReadEvidence $evidence,
        string $session,
    ): void {
        if (! $this->releaseAfterFailure($connection, $resources, $evidence)) {
            $evidence->finish(Consistency::NotEstablished, Observation::Unconfirmed, HostAction::StopAndReconcileConnection);

            return;
        }
        $stages = [
            [Stage::ConfirmBeforeEnd, fn() => $this->confirmSession($connection, $resources, $session, true)],
            [Stage::Rollback, fn() => $this->control($connection, self::ROLLBACK)],
            [Stage::ConfirmAfterEnd, fn() => $this->confirmSession($connection, $resources, $session, false)],
        ];
        foreach ($stages as [$stage, $cleanup]) {
            try {
                $cleanup();
            } catch (Throwable $failure) {
                $evidence->cleanupFailed(
                    $resources->releaseFailure() === $failure ? Stage::CursorRelease : $stage,
                    $failure,
                    $connection->failureFacts(),
                );
                $this->releaseAfterFailure($connection, $resources, $evidence);
                $evidence->finish(Consistency::NotEstablished, Observation::Unconfirmed, HostAction::StopAndReconcileConnection);

                return;
            }
            if ($stage === Stage::Rollback) {
                $evidence->acknowledged(Outcome::RolledBack);
            }
        }

        $evidence->cleanupConfirmed();
        $evidence->finish(Consistency::NotEstablished, Observation::IdleObserved, HostAction::None);
    }

    /**
     * Records the primary failure with facts read at the failed call. A failed
     * tracked cursor release is recorded as CURSOR_RELEASE wherever it occurs.
     */
    private function failedAt(PaginationConnection $connection, SnapshotReadResources $resources, PageReadEvidence $evidence, Throwable $failure): void
    {
        $evidence->failed(
            $failure,
            $connection->failureFacts(),
            $resources->releaseFailure() === $failure ? Stage::CursorRelease : null,
        );
    }

    /**
     * Settles an outstanding cursor after a failure without replacing the
     * primary failure. A cursor whose release already failed is never closed
     * again and leaves cleanup unresolved without a new error. Returns
     * whether no cursor remains outstanding.
     */
    private function releaseAfterFailure(PaginationConnection $connection, SnapshotReadResources $resources, PageReadEvidence $evidence): bool
    {
        if (! $resources->isOutstanding()) {
            return true;
        }
        if ($resources->releaseFailure() !== null) {
            $evidence->cleanupUnresolved();

            return false;
        }
        try {
            $resources->release();
        } catch (Throwable $failure) {
            $evidence->cleanupFailed(Stage::CursorRelease, $failure, $connection->failureFacts());

            return false;
        }
        $evidence->cleanupConfirmed();

        return true;
    }

    /**
     * Inspects the same Host session after a Host-managed read failure whose
     * cursor is confirmed released. Returns the refreshed active state, or
     * null when the same session cannot be confirmed. Never throws.
     */
    private function observeAfterFailure(
        PaginationConnection $connection,
        SnapshotReadResources $resources,
        PageReadEvidence $evidence,
        string $session,
    ): ?bool {
        try {
            return $this->sessionActive($connection, $resources, $session);
        } catch (Throwable $failure) {
            if ($resources->releaseFailure() === $failure) {
                $evidence->cleanupFailed(Stage::CursorRelease, $failure, $connection->failureFacts());
            }
            $this->releaseAfterFailure($connection, $resources, $evidence);

            return null;
        }
    }

    private function isEligible(PaginationConnection $connection): bool
    {
        return $connection->isExactNativeClass()
            && $connection->attribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            && $connection->attribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_EXCEPTION
            && $connection->attribute(PDO::ATTR_STATEMENT_CLASS) === [PDOStatement::class]
            && ! $connection->attribute(PDO::ATTR_PERSISTENT);
    }

    /** @return array{string, bool} */
    private function sessionSettings(PaginationConnection $connection, SnapshotReadResources $resources): array
    {
        $row = $this->rows($connection, $resources, 'SELECT CONNECTION_ID(), @@SESSION.autocommit')[0] ?? [];
        $session = $this->sessionId($row[0] ?? null);
        $autocommit = $row[1] ?? null;
        if (! in_array($autocommit, [0, 1, '0', '1'], true)) {
            throw new PaginationExecutionException('Could not determine server autocommit status.');
        }

        return [$session, (string) $autocommit === '1'];
    }

    private function confirmSession(PaginationConnection $connection, SnapshotReadResources $resources, string $session, bool $active): void
    {
        if ($this->sessionActive($connection, $resources, $session) !== $active) {
            throw new PaginationExecutionException('Could not confirm the page read session and transaction state.');
        }
    }

    /**
     * Confirms the same session with a tracked and released read-only
     * CONNECTION_ID() and returns the driver state refreshed by that reply.
     * Reads no table and sends no transaction control.
     */
    private function sessionActive(PaginationConnection $connection, SnapshotReadResources $resources, string $session): bool
    {
        $row = $this->rows($connection, $resources, 'SELECT CONNECTION_ID()')[0] ?? [];
        if ($this->sessionId($row[0] ?? null) !== $session) {
            throw new PaginationExecutionException('Could not confirm the page read session.');
        }

        return $connection->inTransaction();
    }

    private function sessionId(mixed $id): string
    {
        if ((! is_int($id) && ! is_string($id)) || preg_match('/\A[1-9][0-9]*\z/', (string) $id) !== 1) {
            throw new PaginationExecutionException('Could not identify the page read session.');
        }

        return (string) $id;
    }

    /** @return list<list<mixed>> */
    private function rows(PaginationConnection $connection, SnapshotReadResources $resources, string $sql): array
    {
        $statement = $connection->query($sql);
        if ($statement === null) {
            throw new PaginationExecutionException('Could not inspect the page read session.');
        }
        $resources->track($statement);
        $raw = $statement->fetchAll(PDO::FETCH_NUM);
        $resources->release();
        $rows = [];
        foreach ($raw as $row) {
            if (! is_array($row) || ! array_is_list($row)) {
                throw new PaginationExecutionException('Could not interpret the page read session.');
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function control(PaginationConnection $connection, string $sql): void
    {
        if ($connection->exec($sql) === false) {
            throw new PaginationExecutionException('Page read transaction control failed.');
        }
    }
}
