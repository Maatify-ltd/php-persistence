<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Closure;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use PDOStatement;
use Pdo\Mysql;
use Throwable;

/**
 * @internal Holds the Host PDO for the transaction attempt so library frames
 * carry this holder, not the driver, as an ordinary argument. A call that
 * reports failure by return value records the failing object's SQLSTATE and
 * driver code at that call; every later call clears them. A bound holder (the
 * opt-in gate below) additionally makes a best-effort read of fresh facts from
 * the emitting handle when one of its instrumented calls (exec, and the probe's
 * query, fetch and cursor release) itself throws, only while the authority is
 * current before and after the read. attribute() and inTransaction() clear the
 * facts, pass the gate and call directly, and capture none; no throwing site is
 * guaranteed to have facts. The decision rests on the call that threw, never on
 * the type or properties of the Throwable.
 *
 * A bound root transaction opts in with a memory-only authority gate. The gate
 * runs before every PDO or statement interaction of this holder, attribute
 * reads, cursor release and diagnostic reads included, and a closed gate stops
 * that interaction before it reaches the driver. The same opt-in proves EOF of
 * a probe through the statement's error code, so a non-throwing error mode
 * cannot turn a failed fetch into a short result. Without a gate every call is
 * exactly as before.
 */
final class TransactionAttemptConnection
{
    /** @var array{?string, ?int} */
    private array $facts = [null, null];

    /** Runs once, right before the next control statement is dispatched to the driver. */
    private ?Closure $beforeDispatch = null;

    /** @param (Closure(): bool)|null $gate */
    public function __construct(private readonly PDO $pdo, private readonly ?Closure $gate = null) {}

    /** Whether the object is exactly PDO or Pdo\Mysql. No driver call is made. */
    public function isExactNativeClass(): bool
    {
        return $this->pdo::class === PDO::class || $this->pdo::class === Mysql::class;
    }

    /**
     * Registers a marker that runs once, after the gate and immediately before the next exec() reaches the driver.
     * A gate refusal therefore never runs it.
     *
     * @param Closure(): void $marker
     */
    public function beforeNextDispatch(Closure $marker): void
    {
        $this->beforeDispatch = $marker;
    }

    public function attribute(int $attribute): mixed
    {
        $this->facts = [null, null];
        $this->guard();

        return $this->pdo->getAttribute($attribute);
    }

    public function inTransaction(): bool
    {
        $this->facts = [null, null];
        $this->guard();

        return $this->pdo->inTransaction();
    }

    /**
     * Sends one control or probe statement. Evidence from earlier calls is
     * reset first, and the gate check of a bound holder runs before any
     * dispatch: a holder whose authority is no longer current refuses before any
     * driver call. The dispatch marker is optional. When one is registered it
     * runs once, immediately before the statement reaches the driver, so a
     * refusal never marks a statement that was not sent.
     *
     * A thrown failure propagates unchanged. Only a bound holder attempts to keep
     * verified same-handle driver facts for it, best effort and only while its
     * authority is proven current before and after the read, and those facts may
     * be null. A return of false is a reported
     * failure, and the two paths differ: the bound path reads the facts best
     * effort, while the unbound path keeps its existing diagnostic read of the
     * handle's errorInfo(), which is not guarded and may itself throw. So not
     * every false result is guaranteed to yield facts, and the capture is not
     * uniform across the two paths. See captureThrown() and driver() for the
     * bound holder.
     */
    public function exec(string $sql): int|false
    {
        $this->facts = [null, null];
        $this->guard();
        if ($this->beforeDispatch !== null) {
            $marker = $this->beforeDispatch;
            $this->beforeDispatch = null;
            $marker();
        }
        $result = $this->driver(fn(): int|false => $this->pdo->exec($sql), fn(): array => $this->pdo->errorInfo());
        if ($result === false) {
            $this->capture(fn(): array => $this->pdo->errorInfo());
        }

        return $result;
    }

    /**
     * Runs a table-free probe, reads every row and releases the cursor before
     * returning. Returns null when the query or the release reports failure.
     *
     * @return list<mixed>|null
     */
    public function rows(string $sql): ?array
    {
        $this->facts = [null, null];
        $this->guard();
        $statement = $this->driver(fn(): PDOStatement|false => $this->pdo->query($sql), fn(): array => $this->pdo->errorInfo());
        if (! $statement instanceof PDOStatement) {
            $this->capture(fn(): array => $this->pdo->errorInfo());

            return null;
        }
        // Every later call is on the statement: its own handle is the emitting one.
        $info = static fn(): array => $statement->errorInfo();
        if ($this->gate === null) {
            $this->guard();
            $rows = $this->driver(fn(): array => $statement->fetchAll(PDO::FETCH_NUM), $info);
        } else {
            $rows = $this->boundRows(static fn(): array|false => $statement->fetch(PDO::FETCH_NUM), static fn(): ?string => $statement->errorCode(), $info);
            if ($rows === null) {
                return null;
            }
        }
        $this->guard();
        if (! $this->driver(fn(): bool => $statement->closeCursor(), $info)) {
            $this->capture($info);

            return null;
        }

        return array_values($rows);
    }

    /**
     * Bound path: a probe is at most one row, and its result is complete only after a fetch that returned false
     * with the statement's own status exactly 00000. Anything else, an extra row, a missing or
     * noncanonical status (including success-class 01 and no-data 02), is incomplete, never a shorter result.
     * A well formed status outside classes 00 to 02 is a reported failed fetch and yields its facts. Every actual
     * call is guarded first; a refusal reads nothing.
     *
     * @param Closure(): (list<mixed>|false) $fetch The statement's next row, as an exact FETCH_NUM read.
     * @param Closure(): ?string $status The statement's own error code.
     * @param Closure(): array<mixed> $info
     * @return list<list<mixed>>|null
     */
    private function boundRows(Closure $fetch, Closure $status, Closure $info): ?array
    {
        $rows = [];
        while (true) {
            $this->guard();
            $row = $this->driver($fetch, $info);
            if ($row !== false) {
                if ($rows !== []) {
                    return null;
                }
                $rows[] = $row;

                continue;
            }
            $this->guard();
            // A status read is not a SQL operation: if it throws, the Throwable is the host's and no other
            // handle fact may be attributed to it; a missing status is an unresolved observation, not a diagnostic.
            $code = $status();
            if ($code === '00000') {
                return $rows;
            }
            if (is_string($code) && preg_match('/\A(?!0[0-2])[0-9A-Z]{5}\z/', $code) === 1) {
                $this->capture($info, $code);
            }

            return null;
        }
    }

    /**
     * The SQLSTATE and numeric code of the most recent call. Without a gate,
     * only when that call reported failure by return value (unchanged legacy
     * behavior). A bound holder also keeps verified same-handle facts when an
     * instrumented call (exec, or the probe's query, fetch or cursor release)
     * itself threw, best effort and only while its authority was current;
     * attribute() and inTransaction() never provide any. Read locally without
     * SQL.
     *
     * @return array{?string, ?int}
     */
    public function failureFacts(): array
    {
        return $this->facts;
    }

    /** Memory only; throws before any driver interaction when the authority is no longer current. */
    private function guard(): void
    {
        if ($this->gate !== null && ! ($this->gate)()) {
            throw new TransactionExecutionException('The bound transaction authority is no longer current.');
        }
    }

    /**
     * One actual driver call. Without a gate it is exactly the call. A bound holder, when the call itself throws,
     * captures fresh facts from the emitting handle; the decision rests on where the Throwable came from (this call),
     * never on its type, and a guard refusal is raised outside this method so it reads nothing.
     *
     * @template T
     * @param Closure(): T $call
     * @param Closure(): array<mixed> $info The emitting handle's diagnostic read.
     * @return T
     */
    private function driver(Closure $call, Closure $info): mixed
    {
        if ($this->gate === null) {
            return $call();
        }
        try {
            return $call();
        } catch (Throwable $failure) {
            $this->captureThrown($info);

            throw $failure;
        }
    }

    /**
     * Facts of a call that reported failure by return value. Without a gate the read is exactly as before; a bound
     * holder reads only while authority is current, and keeps the facts only if it still is when the read completed.
     *
     * @param Closure(): array<mixed> $read
     * @param ?string $reportedState The SQLSTATE the driver reported by its own error code, which the facts must match.
     */
    private function capture(Closure $read, ?string $reportedState = null): void
    {
        if ($this->gate === null) {
            $this->store($read());

            return;
        }
        $this->captureThrown($read, $reportedState);
    }

    /**
     * Fresh same-handle facts of a failed call. Best effort and gated: a secondary failure, a closed gate before
     * the read, loss of authority while reading or a status that contradicts the driver's own code yields no facts
     * and never replaces the first Throwable.
     *
     * @param Closure(): array<mixed> $read
     */
    private function captureThrown(Closure $read, ?string $reportedState = null): void
    {
        try {
            if ($this->gate !== null && ! ($this->gate)()) {
                return;
            }
            $errorInfo = $read();
            if ($this->gate !== null && ! ($this->gate)()) {
                return;
            }
        } catch (Throwable) {
            return;
        }
        if ($reportedState !== null && ($errorInfo[0] ?? null) !== $reportedState) {
            return;
        }
        $this->store($errorInfo);
    }

    /** @param array<mixed> $errorInfo */
    private function store(array $errorInfo): void
    {
        $state = $errorInfo[0] ?? null;
        $code = $errorInfo[1] ?? null;
        $valid = is_string($state) && preg_match('/\A[0-9A-Z]{5}\z/', $state) === 1 && $state !== '00000';
        $this->facts = [is_string($state) ? $state : null, is_int($code) ? $code : null];
        if ($this->gate !== null && ! $valid) {
            $this->facts = [null, null];
        }
    }
}
