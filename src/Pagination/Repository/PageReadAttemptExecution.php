<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Repository;

use Closure;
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
use SensitiveParameter;
use Throwable;

/**
 * The single page read attempt engine behind {@see PdoOneShotPageReadAttempt}
 * and the deprecated {@see PdoPageReadAttempt} facade. It owns the one-shot
 * state, the admission, the Owned and Host-managed state machines, and the
 * terminal settlement receipt, and runs the one page engine
 * {@see PdoPaginationExecution}. It creates no native exception for a repeated
 * or reentrant call: the public facade that received it refuses it, with its
 * own documented exception type, before any driver call.
 *
 * The policy is supplied as a reader, evaluated only where the state machine
 * needs it, so a facade whose policy was never initialized fails exactly where
 * the published class did and not earlier.
 *
 * @internal Not part of the public API. Use a public page read facade.
 */
final class PageReadAttemptExecution
{
    private const SET_ISOLATION = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';
    private const START = 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY';
    private const COMMIT = 'COMMIT AND NO CHAIN NO RELEASE';
    private const ROLLBACK = 'ROLLBACK AND NO CHAIN NO RELEASE';

    private bool $started = false;

    private ?PageReadSettlementDTO $settlement = null;

    /** @param Closure(): PageReadPolicyEnum $policy Reads the facade's immutable policy when first needed. */
    public function __construct(private readonly Closure $policy) {}

    /**
     * Consumes the attempt. Returns false, with no other effect, when it was
     * already consumed, so the facade can refuse a repeated or reentrant call.
     */
    public function claim(): bool
    {
        if ($this->started) {
            return false;
        }
        $this->started = true;

        return true;
    }

    /** Null before and during the attempt, then the same immutable receipt without I/O. */
    public function settlement(): ?PageReadSettlementDTO
    {
        return $this->settlement;
    }

    /**
     * Runs one already claimed attempt and publishes its terminal receipt.
     *
     * Internal caller precondition: call this at most once per engine, only
     * after claim() returned true. This method has no guard of its own, so a
     * second call would execute the attempt again; it is not for independent
     * use. The facade passes only the driver holder, never the PDO. The
     * receipt is published once, when the first invocation exits, whether it
     * returns or throws, and the original Throwable keeps precedence.
     *
     * @template TItem of array<array-key, mixed>|object
     * @param callable(array<string, mixed>): TItem $mapper
     * @return PageResultDTO<TItem>
     */
    public function attempt(
        PaginationConnection $connection,
        PdoPaginationQueryDescriptor $query,
        PageRequest $request,
        PaginationConfig $config,
        callable $mapper,
    ): PageResultDTO {
        $evidence = new PageReadEvidence();

        try {
            return $this->read($connection, $query, $request, $config, $mapper, $evidence);
        } finally {
            $this->settlement = $evidence->settle();
        }
    }

    /**
     * Admission, policy and ownership selection of one page read.
     * - Admission checks the connection attributes only. A failure of that
     *   check, or an ineligible connection, is a refusal before the preflight:
     *   nothing is observed (NotObserved) and no Host action is owed (None).
     * - Any failure in the preflight, which covers both state reads
     *   (inTransaction() before and after) and the session-settings read, is
     *   uncertain: the observation is Unconfirmed and the Host is asked to
     *   StopAndReconcileConnection. A release of a cursor that may have been
     *   opened is attempted where it applies. That attempt may itself be refused
     *   or may record a cleanup failure, so success of the release is never
     *   claimed here, and the first Throwable stays primary.
     * - Once the preflight completed, the driver state must agree across it. A
     *   changed state is an observed disagreement: the scope is left to the Host
     *   (ResolveHostScope) and it is never an idle admission.
     * - The Host scope is chosen only after the policy has allowed it. An active
     *   transaction, or autocommit off, is Host-managed. The strict policy
     *   refuses it with the observed state and no Host action; otherwise the
     *   Host-managed read runs. An idle session with autocommit on is Owned.
     * The receipt reports what was observed and creates no new authority.
     *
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
            if (($this->policy)() === PageReadPolicyEnum::SnapshotRequired) {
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
            $page = (new PdoPaginationExecution())->paginateOn($connection, $query, $request, $config, $this->boundary($mapper, $evidence), $resources);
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
            $page = (new PdoPaginationExecution())->paginateOn($connection, $query, $request, $config, $this->boundary($mapper, $evidence), $resources);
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
     * Wraps the Host mapper at its actual invocation boundary. A Throwable the
     * mapper itself throws is an external failure: the first failure is latched
     * as a Read failure with no driver facts, and the exact same object is
     * rethrown. Its diagnostics are never read to decide where it came from, so
     * a PDOException with readable errorInfo, or one raised by another resource
     * the mapper uses, cannot supply the receipt's SQLSTATE or driver code.
     * Failures of the library's own driver calls do not pass through here and
     * keep their existing diagnostic precedence. The mapper receives the same
     * row and is called the same number of times; this adds no driver call.
     *
     * The wrapper is return-transparent: it declares no native return type, so
     * whatever the mapper returns reaches the engine unchanged and the engine's
     * single validator (assertMappedItem) alone refuses an invalid result with
     * the package exception. A value the mapper returns is never retyped here,
     * and a TypeError the mapper itself throws is external and keeps its identity.
     *
     * @template TItem of array<array-key, mixed>|object
     * @param callable(array<string, mixed>): TItem $mapper
     * @return Closure(array<string, mixed>): TItem
     */
    private function boundary(callable $mapper, PageReadEvidence $evidence): Closure
    {
        $guarded = static function (#[SensitiveParameter] array $row) use ($mapper, $evidence) {
            /** @var array<string, mixed> $row The paginator passes only associative data rows. */
            try {
                return $mapper($row);
            } catch (Throwable $failure) {
                $evidence->mapperFailed();

                throw $failure;
            }
        };

        return $guarded;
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
