<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Repository;

use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\DTO\PageReadSettlementDTO;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\PhpPersistence\Pagination\Enum\PageReadPolicyEnum;
use Maatify\PhpPersistence\Pagination\Exception\InvalidPaginationQueryException;
use Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException;
use Maatify\PhpPersistence\Pagination\Exception\PaginationLifecycleException;
use PDO;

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
 *
 * A repeated or reentrant call, an explicit serialization and an explicit
 * restoration are refused with {@see PaginationLifecycleException}, before any
 * I/O and without replacing the first receipt. Restoration is refused
 * unconditionally, without reading any serialized field or uninitialized
 * property. A genuine external Throwable, including a native LogicException
 * thrown by the mapper, escapes unchanged. The policy is a promoted readonly
 * property: an explicit repeated constructor call is a PHP engine Error and
 * never resets a started or consumed attempt. This class is the compliant
 * replacement of the deprecated {@see PdoPageReadAttempt}; both are facades
 * over one internal engine.
 */
final class PdoOneShotPageReadAttempt
{
    /** Created on first use, never reset: no lifecycle path can revive a consumed attempt. */
    private ?PageReadAttemptExecution $execution = null;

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
     * The receipt and the Host action it names belong only to the first
     * attempted read and the PDO it used. A repeated or reentrant call is
     * refused before admission and before any PDO I/O, possibly with a
     * different PDO; that PDO is never covered by the receipt, which stays the
     * original one (null while the original call is still running). Apply the
     * guidance above only to the invocation the receipt records, and take no
     * recovery or connection-reuse authority from it for any other PDO. The
     * lifecycle refusal created here uses PaginationLifecycleException. A
     * driver or mapper Throwable is propagated unchanged, even if it is itself
     * a PaginationLifecycleException: such an external Throwable is not a
     * lifecycle refusal created by this class, and the caught type alone does
     * not establish its origin.
     *
     * @template TItem of array<array-key, mixed>|object
     *
     * @param PDO $pdo The Host's connection. The Host keeps ownership and serializes its use during this call.
     * @param callable(array<string, mixed>): TItem $mapper Must not use the same PDO.
     *
     * @return PageResultDTO<TItem>
     *
     * @throws PaginationLifecycleException When this attempt already started. No I/O is made and the receipt is not replaced.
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
        $execution = $this->execution();
        if (! $execution->claim()) {
            // A repeated or reentrant call never keeps the driver in this frame's trace.
            unset($pdo);

            throw new PaginationLifecycleException('A page read attempt can only run once.');
        }
        // Library frames below carry the holder, never the driver.
        $connection = new PaginationConnection($pdo, true);
        unset($pdo);

        return $execution->attempt($connection, $query, $request, $config, $mapper);
    }

    /** Null before and during the attempt, then the same immutable receipt without I/O. */
    public function settlement(): ?PageReadSettlementDTO
    {
        return $this->execution?->settlement();
    }

    private function __clone() {}

    /**
     * @return array<array-key, mixed>
     *
     * @throws PaginationLifecycleException Always. An attempt is bound to one call on a live connection.
     */
    public function __serialize(): array
    {
        throw new PaginationLifecycleException('A page read attempt cannot be serialized.');
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws PaginationLifecycleException Always, before any serialized field or uninitialized property is inspected.
     */
    public function __unserialize(array $data): void
    {
        throw new PaginationLifecycleException('A page read attempt cannot be restored from serialized data.');
    }

    private function execution(): PageReadAttemptExecution
    {
        return $this->execution ??= new PageReadAttemptExecution(fn(): PageReadPolicyEnum => $this->policy);
    }
}
