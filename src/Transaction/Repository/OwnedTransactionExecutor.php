<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Closure;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use PDOException;
use Pdo\Mysql;
use Throwable;

/**
 * Runs a callback in a transaction that this executor begins itself and, when
 * deadlock retries are configured, replays the whole transaction after a MySQL
 * deadlock.
 *
 * Transaction control is fail-closed: a beginTransaction() that returns false
 * stops before the callback, and a commit() that returns false is never
 * reported as success; both throw TransactionExecutionException (after a
 * best-effort rollback for COMMIT). Thrown control failures propagate unchanged.
 *
 * Replay happens only when all of the following hold; otherwise the failure is
 * handled exactly like a non-retrying owned transaction (best-effort rollback,
 * the original Throwable is rethrown unchanged):
 * - the callback (not BEGIN or COMMIT) threw a PDOException whose errorInfo is
 *   SQLSTATE 40001 with driver code 1213;
 * - a retry is still available (at most 3);
 * - the driver still reports the transaction as active when the deadlock
 *   arrives: pdo_mysql derives inTransaction() from the last successful server
 *   reply, so for a victim on this connection it still reports the runner's
 *   transaction (the deadlock came as an error reply). If it already reports
 *   none, the transaction had ended before the deadlock (for example the
 *   callback committed or rolled it back) and is never replayed;
 * - a no-op statement (DO 0) then succeeds and the server reports no active
 *   transaction any more (InnoDB rolled back the whole victim transaction).
 *
 * Neither check proves transaction identity. Keeping the runner-owned
 * transaction intact is a mandatory precondition of replay: a callback that
 * ends it and leaves this connection inside ANOTHER transaction when a deadlock
 * hits it (an explicit new BEGIN, or an implicit commit followed by an implicit
 * transaction under autocommit = 0) looks exactly like a deadlock victim and is
 * outside the supported contract.
 *
 * Delays before retry 1, 2 and 3: none, uniform 0-10 ms, uniform 0-20 ms. No
 * transaction (and no lock) is held while waiting.
 *
 * On a native PDO or Pdo\Mysql instance with the mysql driver, the owned
 * transaction ends with COMMIT AND NO CHAIN NO RELEASE or ROLLBACK AND NO CHAIN
 * NO RELEASE. An acknowledged end then neither starts a follow-up transaction
 * nor closes the session, whatever its completion_type. A failed or lost end
 * confirms nothing about the session: the original Throwable and its
 * precedence are kept, cleanup stays best effort, and the failure is no
 * evidence that the connection can be reused. The session setting itself is
 * not changed. When the driver already reports no active transaction,
 * PDO::commit() is called and keeps its failure. A PDO subclass and other
 * drivers keep PDO::commit() and PDO::rollBack(), so subclass overrides still
 * run.
 *
 * @internal Shared owned-transaction mechanism for the transaction runners and raw Ordering.
 */
final readonly class OwnedTransactionExecutor
{
    public const MAX_DEADLOCK_RETRIES = 3;

    private const DEADLOCK_SQLSTATE = '40001';
    private const DEADLOCK_DRIVER_CODE = 1213;
    private const SERVER_STATE_PROBE = 'DO 0';
    private const MYSQL_COMMIT = 'COMMIT AND NO CHAIN NO RELEASE';
    private const MYSQL_ROLLBACK = 'ROLLBACK AND NO CHAIN NO RELEASE';

    /** @var Closure(int): void */
    private Closure $sleep;

    /** @var Closure(int, int): int */
    private Closure $randomDelay;

    /**
     * @param (Closure(int): void)|null     $sleep       receives microseconds; defaults to usleep()
     * @param (Closure(int, int): int)|null $randomDelay inclusive microsecond bounds; defaults to random_int()
     *
     * @throws InvalidTransactionConfigurationException when $maxDeadlockRetries is outside 0..3
     */
    public function __construct(
        private PDO $pdo,
        private int $maxDeadlockRetries,
        ?Closure $sleep = null,
        ?Closure $randomDelay = null,
    ) {
        if ($maxDeadlockRetries < 0 || $maxDeadlockRetries > self::MAX_DEADLOCK_RETRIES) {
            throw new InvalidTransactionConfigurationException(sprintf(
                'maxDeadlockRetries must be between 0 and %d, %d given.',
                self::MAX_DEADLOCK_RETRIES,
                $maxDeadlockRetries,
            ));
        }

        $this->sleep = $sleep ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
        $this->randomDelay = $randomDelay ?? static fn(int $min, int $max): int => random_int($min, $max);
    }

    /**
     * Precondition: the caller has observed that no transaction is active on the connection.
     *
     * @template TResult
     *
     * @param callable(): TResult $callback
     * @param bool $rollBackOnFalse Require an acknowledged rollback and an idle connection before returning false.
     *
     * @return TResult
     */
    public function run(callable $callback, bool $rollBackOnFalse = false): mixed
    {
        $retry = 0;
        $mysql = self::endsWithoutChainOrRelease($this->pdo);

        while (true) {
            if (!$this->pdo->beginTransaction()) {
                throw new TransactionExecutionException(
                    'PDO beginTransaction() failed without throwing; the callback was not run.',
                );
            }

            try {
                $result = $callback();
            } catch (Throwable $throwable) {
                if ($retry < $this->maxDeadlockRetries && $this->isDeadlock($throwable) && $this->deadlockEndedOwnedTransaction()) {
                    $retry++;
                    $this->waitBeforeRetry($retry);

                    continue;
                }

                $this->rollBackIfActive($mysql);

                throw $throwable;
            }

            if ($rollBackOnFalse && $result === false) {
                if (!$this->pdo->inTransaction() || !$this->rollBackToIdle($mysql)) {
                    throw new TransactionExecutionException('Unable to confirm rollback of the incomplete operation.');
                }

                return $result;
            }

            try {
                $committed = $this->commit($mysql);
            } catch (Throwable $throwable) {
                $this->rollBackIfActive($mysql);

                throw $throwable;
            }

            if (!$committed) {
                $this->rollBackIfActive($mysql);

                throw new TransactionExecutionException(
                    'PDO commit() failed without throwing; the transaction is not reported as committed.',
                );
            }

            return $result;
        }
    }

    /**
     * Classifies the callback Throwable by its driver diagnostics. Reading them
     * is best effort: an extensible Host class may throw from its accessor, and
     * unreadable diagnostics never establish a deadlock or a replay. The caller
     * then takes the usual best-effort rollback and rethrows the original
     * Throwable, which this secondary failure never replaces.
     */
    private function isDeadlock(Throwable $throwable): bool
    {
        if (!$throwable instanceof PDOException) {
            return false;
        }

        try {
            $errorInfo = $throwable->errorInfo;
        } catch (Throwable) {
            return false;
        }

        return is_array($errorInfo)
            && ($errorInfo[0] ?? null) === self::DEADLOCK_SQLSTATE
            && ($errorInfo[1] ?? null) === self::DEADLOCK_DRIVER_CODE;
    }

    /**
     * Fail-closed attribution of the transaction end to the deadlock (see the
     * class documentation): the driver must still report the runner's
     * transaction (otherwise it had already ended before the deadlock), and
     * after a successful no-op statement the server must report none (otherwise
     * the deadlock did not end it, for example a 1213 raised by another
     * connection used inside the callback). Any failure means: not proven.
     */
    private function deadlockEndedOwnedTransaction(): bool
    {
        try {
            if (!$this->driverReportsTransaction()) {
                return false;
            }

            if ($this->pdo->exec(self::SERVER_STATE_PROBE) === false) {
                return false;
            }

            return !$this->driverReportsTransaction();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The transaction state reported by the driver. It changes with successful
     * statements on the connection (here: the probe), so it is read each time.
     *
     * @phpstan-impure
     */
    private function driverReportsTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    private function waitBeforeRetry(int $retry): void
    {
        $ceilingMicroseconds = match ($retry) {
            1 => 0,
            2 => 10_000,
            default => 20_000,
        };

        if ($ceilingMicroseconds === 0) {
            return;
        }

        ($this->sleep)(($this->randomDelay)(0, $ceilingMicroseconds));
    }

    /**
     * Only an exact native pdo_mysql class uses the explicit end. A subclass keeps
     * its commit() and rollBack() overrides, and the class check runs first.
     */
    private static function endsWithoutChainOrRelease(PDO $pdo): bool
    {
        return ($pdo::class === PDO::class || $pdo::class === Mysql::class)
            && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Ends the owned transaction without a chained transaction or session release on native pdo_mysql. */
    private function commit(bool $mysql): bool
    {
        if (!$mysql || !$this->pdo->inTransaction()) {
            return $this->pdo->commit();
        }

        return $this->pdo->exec(self::MYSQL_COMMIT) !== false;
    }

    private function rollBack(bool $mysql): bool
    {
        if (!$mysql) {
            return $this->pdo->rollBack();
        }

        return $this->pdo->exec(self::MYSQL_ROLLBACK) !== false;
    }

    private function rollBackToIdle(bool $mysql): bool
    {
        return $this->rollBack($mysql) && !$this->pdo->inTransaction();
    }

    private function rollBackIfActive(bool $mysql): void
    {
        try {
            if ($this->pdo->inTransaction()) {
                $this->rollBack($mysql);
            }
        } catch (Throwable) {
            // A failed state check or rollback must not mask the primary failure.
        }
    }
}
