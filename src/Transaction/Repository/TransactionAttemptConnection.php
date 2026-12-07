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
 * driver code at that call; every later call clears them.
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

    public function exec(string $sql): int|false
    {
        $this->facts = [null, null];
        $this->guard();
        if ($this->beforeDispatch !== null) {
            $marker = $this->beforeDispatch;
            $this->beforeDispatch = null;
            $marker();
        }
        try {
            $result = $this->pdo->exec($sql);
        } catch (Throwable $failure) {
            $this->captureThrown(fn(): array => $this->pdo->errorInfo());

            throw $failure;
        }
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
        $handle = $this->pdo;
        try {
            $statement = $this->pdo->query($sql);
            if (! $statement instanceof PDOStatement) {
                $this->capture(fn(): array => $this->pdo->errorInfo());

                return null;
            }
            $handle = $statement;
            $this->guard();
            $rows = $statement->fetchAll(PDO::FETCH_NUM);
            if ($this->gate !== null) {
                // Bound path: a fetch that failed without throwing must not read as a complete, shorter result.
                $this->guard();
                $code = $statement->errorCode();
                if ($code !== '00000' && (! is_string($code) || preg_match('/\A0[0-2][0-9A-Z]{3}\z/', $code) !== 1)) {
                    $this->capture(fn(): array => $statement->errorInfo());

                    return null;
                }
            }
            $this->guard();
            if (! $statement->closeCursor()) {
                $this->capture(fn(): array => $statement->errorInfo());

                return null;
            }
        } catch (Throwable $failure) {
            if ($this->gate !== null && ! $failure instanceof TransactionExecutionException) {
                $this->captureThrown(fn(): array => $handle->errorInfo());
            }

            throw $failure;
        }

        return array_values($rows);
    }

    /**
     * The SQLSTATE and numeric code of the most recent call, only when that
     * call reported failure by return value. Read locally without SQL.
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
     * Facts of a call that reported failure by return value. Without a gate the read is exactly as before; a bound
     * holder reads only while authority is current, and keeps the facts only if it still is when the read completed.
     *
     * @param Closure(): array<mixed> $read
     */
    private function capture(Closure $read): void
    {
        if ($this->gate === null) {
            $this->store($read());

            return;
        }
        $this->captureThrown($read);
    }

    /**
     * Fresh same-handle facts right after a call threw. Best effort and gated: a secondary failure, a closed gate
     * before the read or loss of authority while reading yields no facts and never replaces the first Throwable.
     *
     * @param Closure(): array<mixed> $read
     */
    private function captureThrown(Closure $read): void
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
