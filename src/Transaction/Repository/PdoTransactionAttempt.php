<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use LogicException;
use Maatify\PhpPersistence\Transaction\Command\TransactionDecisionCommand;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;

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
 *
 * Lifecycle refusals of this class are native {@see LogicException}s: a
 * repeated or reentrant call, an explicit serialization and an explicit
 * restoration. They are kept unchanged for existing callers, as a thin facade
 * over the same internal engine as {@see PdoOneShotTransactionAttempt}.
 *
 * @deprecated Use {@see PdoOneShotTransactionAttempt}, which has the same
 *     capability, receipt and behavior but refuses a repeated or reentrant call,
 *     serialization and restoration with {@see \Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException},
 *     a Maatify exception carrying the package marker. This class cannot be
 *     corrected in place: {@see \Maatify\Exceptions\Exception\MaatifyException}
 *     extends RuntimeException, so one object cannot also be a LogicException,
 *     and replacing the thrown type would break published catch behavior.
 *     Its behavior is unchanged while supported; see DEPRECATIONS.md.
 */
final class PdoTransactionAttempt
{
    /** Created on first use, never reset: a repeated explicit constructor call cannot revive a consumed attempt. */
    private ?TransactionAttemptExecution $execution = null;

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
     * The receipt and the Host action it names belong only to the first
     * attempted operation and the PDO that operation used. A repeated or
     * reentrant call is refused before admission and before any PDO I/O,
     * possibly with a different PDO; that PDO is never covered by the receipt,
     * which stays the original one (null while the original call is still
     * running). Apply the guidance above only to the invocation the receipt
     * records, and take no recovery or connection-reuse authority from it for
     * any other PDO. The Host must not pass a PDO that another capability has
     * claimed or retired; that is an existing Host precondition, see the
     * Package Reference section 5.2.4. The lifecycle refusal created here
     * uses LogicException. A driver or callback Throwable is propagated
     * unchanged, even if it is itself a LogicException. Such an external
     * Throwable is not a lifecycle refusal created by this class; the caught
     * type alone does not establish its origin.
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
        $execution = $this->execution();
        if (! $execution->claim()) {
            // A repeated or reentrant call never keeps the driver in this frame's trace.
            unset($pdo);

            throw new LogicException('A transaction attempt can only run once.');
        }
        // Library frames below carry the holder, never the driver.
        $connection = new TransactionAttemptConnection($pdo);
        unset($pdo);

        return $execution->attempt($connection, $callback, false);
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
     * Lifecycle, exception and Host action rules are those of run(), including
     * that the receipt covers only the first attempted operation and its PDO.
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
        $execution = $this->execution();
        if (! $execution->claim()) {
            unset($pdo);

            throw new LogicException('A transaction attempt can only run once.');
        }
        $connection = new TransactionAttemptConnection($pdo);
        unset($pdo);

        return $execution->attempt($connection, $callback, true);
    }

    /** Null before and during the attempt, then the same immutable receipt without I/O. */
    public function settlement(): ?TransactionAttemptSettlementDTO
    {
        return $this->execution?->settlement();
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

    private function execution(): TransactionAttemptExecution
    {
        return $this->execution ??= new TransactionAttemptExecution();
    }
}
