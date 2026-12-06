<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Closure;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use PDO;
use PDOException;
use PDOStatement;
use SensitiveParameter;
use Throwable;

/**
 * Driver calls and lossless evidence capture for the matched mutation window.
 *
 * @internal
 * @phpstan-type Session array{id: string, autocommit: int, version: string, sqlMode: string, foreignKeys: int, uniqueChecks: int, isolation: string, readOnly: int}
 */
final class MatchedMutationDriver
{
    private bool $cursorReleased = true;
    private bool $transportUsable = true;
    private ?Throwable $diagnosedFailure = null;
    /** @var array{?string, ?int} */
    private array $driverEvidence = [null, null];

    /**
     * @param (Closure(): bool)|null $gate Memory-only authority check of a bound attempt. Null keeps every unbound
     *     path exactly as published. When set, it runs before each PDO or statement interaction, including attribute
     *     reads, cursor release and diagnostic reads, and a false answer stops that interaction.
     */
    public function __construct(#[SensitiveParameter] private readonly PDO $pdo, private readonly ?Closure $gate = null) {}

    /** Memory-only: no driver call, no SQL, no probe. */
    private function gate(Stage $stage): void
    {
        if ($this->gate !== null && ! ($this->gate)()) {
            throw new MatchedMutationExecutionException('The matched mutation authority is no longer current.', $stage);
        }
    }

    private function pdo(Stage $stage): PDO
    {
        $this->gate($stage);

        return $this->pdo;
    }

    /**
     * The one internal driver-eligibility predicate shared by the unbound and the bound identity paths: exact
     * class, mysql driver, non-persistent, default statement class. A bound caller passes its authority gate,
     * which runs before every attribute read; null keeps the unbound reads exactly as published.
     *
     * @param (Closure(): bool)|null $gate
     */
    public static function eligibleForIdentity(#[SensitiveParameter] PDO $pdo, ?Closure $gate = null): bool
    {
        $read = static function (int $attribute) use ($pdo, $gate): mixed {
            if ($gate !== null && ! $gate()) {
                throw new MatchedMutationExecutionException('The matched mutation authority is no longer current.', Stage::Admission);
            }

            return $pdo->getAttribute($attribute);
        };

        return ($pdo::class === PDO::class || $pdo::class === \Pdo\Mysql::class)
            && $read(PDO::ATTR_DRIVER_NAME) === 'mysql'
            && ! $read(PDO::ATTR_PERSISTENT)
            && $read(PDO::ATTR_STATEMENT_CLASS) === [PDOStatement::class];
    }

    /**
     * Runs table-free probes and reads the driver state only after cursor release.
     *
     * @param bool $allowGuardedNonStrict Permits only the opt-in identity path to normalize a null-fetched SQL
     *     mode after proving PDO NULL_EMPTY_STRING and a non-null, zero-length server mode. False preserves
     *     the published probe interpretation. No unverified mode is accepted or Host attribute changed.
     * @return array{Session, bool}
     */
    public function inspect(Stage $stage, bool $allowGuardedNonStrict = false): array
    {
        $sql = 'SELECT CONNECTION_ID(), @@SESSION.autocommit, VERSION(), @@SESSION.sql_mode, '
            . '@@SESSION.foreign_key_checks, @@SESSION.unique_checks';
        $row = $this->queryOne($sql, $stage);
        // Only the opt-in identity path may interpret PDO's established empty-string conversion.
        // A second, nonempty-valued probe proves that the server mode itself is non-null and empty.
        if (count($row) === 6 && $row[3] === null && $allowGuardedNonStrict
            && $this->pdo($stage)->getAttribute(PDO::ATTR_ORACLE_NULLS) === PDO::NULL_EMPTY_STRING
        ) {
            $emptyMode = $this->queryOne('SELECT @@SESSION.sql_mode IS NOT NULL, LENGTH(@@SESSION.sql_mode)', $stage);
            if (count($emptyMode) === 2
                && in_array($emptyMode[0], [1, '1'], true)
                && in_array($emptyMode[1], [0, '0'], true)
            ) {
                $row[3] = '';
            }
        }
        if (count($row) !== 6
            || (!is_int($row[0]) && !is_string($row[0]))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $row[0]) !== 1
            || !in_array($row[1], [0, '0', 1, '1'], true)
            || !is_string($row[2])
            || $row[2] === ''
            || !is_string($row[3])
            || !in_array($row[4], [0, '0', 1, '1'], true)
            || !in_array($row[5], [0, '0', 1, '1'], true)
        ) {
            throw new MatchedMutationExecutionException('Unable to verify the matched mutation session.', $stage);
        }

        $isMariaDb = stripos($row[2], 'MariaDB') !== false;
        $isolation = $this->queryOne(
            $isMariaDb
                ? 'SELECT @@SESSION.tx_isolation, @@SESSION.tx_read_only'
                : 'SELECT @@SESSION.transaction_isolation, @@SESSION.transaction_read_only',
            $stage,
        );
        if (count($isolation) !== 2
            || !is_string($isolation[0])
            || !in_array($isolation[1], [0, '0', 1, '1'], true)
        ) {
            throw new MatchedMutationExecutionException('Unable to verify the matched mutation transaction defaults.', $stage);
        }

        $session = [
            'id' => (string) $row[0],
            'autocommit' => (int) $row[1],
            'version' => $row[2],
            'sqlMode' => $row[3],
            'foreignKeys' => (int) $row[4],
            'uniqueChecks' => (int) $row[5],
            'isolation' => $isolation[0],
            'readOnly' => (int) $isolation[1],
        ];

        return [$session, $this->pdo($stage)->inTransaction()];
    }

    /** A local hint used only to distinguish a loss of Host activity after a fresh probe. */
    public function activityHint(): bool
    {
        return $this->pdo(Stage::Probe)->inTransaction();
    }

    /** Sends package-owned control SQL, recording driver evidence before any later call. */
    public function control(string $sql, Stage $stage): void
    {
        $this->gate($stage);
        if ($this->driverCall($this->pdo, fn(): int|false => $this->pdo->exec($sql)) === false) {
            throw $this->unacknowledged($this->pdo, $stage, 'The matched mutation transaction command was not acknowledged.');
        }
    }

    /** Verifies one exact target, advances to EOF, and proves cursor release before returning. */
    public function read(SafeMatchedMutationPlan $plan, int $key): bool
    {
        return $this->readTarget(MatchedMutationTarget::legacy($plan, $key));
    }

    /** Locks and verifies the one target row, advances to EOF, and proves cursor release before returning. */
    public function readTarget(#[SensitiveParameter] MatchedMutationTarget $target): bool
    {
        $sql = sprintf('SELECT %s FROM `%s`.`%s` WHERE %s FOR UPDATE', $target->selectList(), $target->schema, $target->table, $target->predicate());
        $statement = $this->prepare($sql, Stage::Read);

        return $this->withinCursor($statement, Stage::Read, function () use ($statement, $target): bool {
            foreach ($target->bindings() as $parameter => $value) {
                $this->bind($statement, $parameter, $value, Stage::Read);
            }
            $this->execute($statement, Stage::Read);
            $row = $this->fetch($statement, Stage::Read);
            if ($row === false) {
                return false;
            }
            $target->verifyRow($row, !$target->isLegacy() && $this->pdo(Stage::Read)->getAttribute(PDO::ATTR_ORACLE_NULLS) === PDO::NULL_EMPTY_STRING);
            if ($this->fetch($statement, Stage::Read) !== false) {
                throw new MatchedMutationExecutionException('The locking read returned more than one target.', Stage::Read);
            }

            return true;
        });
    }

    /**
     * Executes exactly one UPDATE of the already confirmed key.
     *
     * @param non-empty-array<string, int|string|bool|null> $assignments Prevalidated assignments.
     * @param Closure(): void $beforeDispatch Marks the boundary between a known not-sent and a possibly applied UPDATE.
     */
    public function update(
        SafeMatchedMutationPlan $plan,
        int $key,
        #[SensitiveParameter]
        array $assignments,
        Closure $beforeDispatch,
    ): void {
        $this->updateTarget(MatchedMutationTarget::legacy($plan, $key), $assignments, $beforeDispatch);
    }

    /**
     * Executes exactly one UPDATE of the already confirmed target, with the predicate the locking read used.
     *
     * @param non-empty-array<string, int|string|bool|null> $assignments Prevalidated assignments.
     * @param Closure(): void $beforeDispatch Marks the boundary between a known not-sent and a possibly applied UPDATE.
     * @param bool $guardCountedDiagnostics Requires the immediate zero-count/EOF/cursor-release proof for an
     *     opted-in non-strict matched UPDATE, holding the precreated diagnostic and UPDATE statements alive.
     *     False retains the strict path without diagnostic SQL. Nonzero/malformed counts and unacknowledged
     *     diagnostic returns fail at Update; a first genuine driver/Host Throwable is not replaced.
     */
    public function updateTarget(
        #[SensitiveParameter]
        MatchedMutationTarget $target,
        #[SensitiveParameter]
        array $assignments,
        Closure $beforeDispatch,
        bool $guardCountedDiagnostics = false,
    ): void {
        $setParts = [];
        $bindings = [];
        foreach ($assignments as $column => $value) {
            $placeholder = ':value' . count($bindings);
            $setParts[] = sprintf('`%s` = %s', $column, $placeholder);
            $bindings[$placeholder] = $value;
        }
        $sql = sprintf('UPDATE `%s`.`%s` SET %s WHERE %s', $target->schema, $target->table, implode(', ', $setParts), $target->predicate());
        // Keep both statements alive until capture: neither late preparation nor workload destruction may
        // overwrite the execution diagnostics. PDO may internally use text for this constant diagnostic SQL.
        $diagnostic = $guardCountedDiagnostics ? $this->prepare('SHOW COUNT(*) WARNINGS', Stage::Update) : null;
        $statement = $this->prepare($sql, Stage::Update);
        $this->withinCursor($statement, Stage::Update, function () use ($statement, $bindings, $target, $beforeDispatch): void {
            foreach ($bindings as $parameter => $value) {
                $this->bind($statement, $parameter, $value, Stage::Update);
            }
            foreach ($target->bindings() as $parameter => $value) {
                $this->bind($statement, $parameter, $value, Stage::Update);
            }
            // Gate, then marker, then execute with no further gate in between: a rejection must never be recorded
            // after the possible-dispatch marker, and nothing may be marked for a statement that was never sent.
            $this->gate(Stage::Update);
            $beforeDispatch();
            $this->execute($statement, Stage::Update, false);
            $this->gate(Stage::Update);
            if (!in_array($statement->rowCount(), [0, 1], true)) {
                throw new MatchedMutationExecutionException('The matched UPDATE returned an out-of-contract row count.', Stage::Update);
            }
        });
        if ($diagnostic !== null) {
            $this->requireZeroDiagnostics($diagnostic);
        }
    }

    /** Count only; no details, classification, coercion or invented driver evidence. */
    private function requireZeroDiagnostics(#[SensitiveParameter] PDOStatement $statement): void
    {
        $zero = $this->withinCursor($statement, Stage::Update, function () use ($statement): bool {
            $this->execute($statement, Stage::Update);
            $row = $this->fetch($statement, Stage::Update);
            if ($row === false || count($row) !== 1) {
                throw new MatchedMutationExecutionException('The matched UPDATE diagnostic count could not be verified.', Stage::Update);
            }
            $count = $row[0];
            if ((!is_int($count) || $count < 0)
                && (!is_string($count) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $count) !== 1)
            ) {
                throw new MatchedMutationExecutionException('The matched UPDATE diagnostic count could not be verified.', Stage::Update);
            }
            if ($this->fetch($statement, Stage::Update) !== false) {
                throw new MatchedMutationExecutionException('The matched UPDATE diagnostic count returned more than one row.', Stage::Update);
            }

            return $count === 0 || $count === '0';
        });
        if (!$zero) {
            throw new MatchedMutationExecutionException('The guarded non-strict UPDATE produced counted diagnostics; inspect settlement before further connection use.', Stage::Update);
        }
    }

    /** A closed cursor permits a cleanup probe unless the driver reported transport loss. */
    public function mayProbeAfter(): bool
    {
        return $this->cursorReleased && $this->transportUsable;
    }

    /**
     * Only discloses evidence captured for this exact failure.
     *
     * @return array{?string, ?int}
     */
    public function evidenceFor(Throwable $failure): array
    {
        return $failure === $this->diagnosedFailure ? $this->driverEvidence : [null, null];
    }

    /** @return list<mixed> */
    private function queryOne(string $sql, Stage $stage): array
    {
        $this->gate($stage);
        $statement = $this->driverCall($this->pdo, fn(): PDOStatement|false => $this->pdo->query($sql));
        if ($statement === false) {
            throw $this->unacknowledged($this->pdo, $stage, 'The matched mutation session probe was not acknowledged.');
        }

        return $this->withinCursor($statement, $stage, function () use ($statement, $stage): array {
            $row = $this->fetch($statement, $stage);
            if ($row === false || $this->fetch($statement, $stage) !== false) {
                throw new MatchedMutationExecutionException('The matched mutation session probe returned an invalid result.', $stage);
            }

            return $row;
        });
    }

    private function prepare(string $sql, Stage $stage): PDOStatement
    {
        $this->gate($stage);
        $statement = $this->driverCall($this->pdo, fn(): PDOStatement|false => $this->pdo->prepare($sql));
        if ($statement === false) {
            throw $this->unacknowledged($this->pdo, $stage, 'The matched mutation statement could not be prepared.');
        }

        return $statement;
    }

    private function bind(
        #[SensitiveParameter]
        PDOStatement $statement,
        string $parameter,
        #[SensitiveParameter]
        int|string|bool|null $value,
        Stage $stage,
    ): void {
        $type = match (true) {
            is_int($value) => PDO::PARAM_INT,
            is_string($value) => PDO::PARAM_STR,
            is_bool($value) => PDO::PARAM_BOOL,
            $value === null => PDO::PARAM_NULL,
        };

        $this->gate($stage);
        if (!$this->driverCall($statement, static fn(): bool => $statement->bindValue($parameter, $value, $type))) {
            throw $this->unacknowledged($statement, $stage, 'The matched mutation parameter could not be bound.');
        }
    }

    private function execute(#[SensitiveParameter] PDOStatement $statement, Stage $stage, bool $gated = true): void
    {
        if ($gated) {
            $this->gate($stage);
        }
        if (!$this->driverCall($statement, static fn(): bool => $statement->execute())) {
            throw $this->unacknowledged($statement, $stage, 'The matched mutation statement was not acknowledged.');
        }
    }

    /** @return list<mixed>|false */
    private function fetch(#[SensitiveParameter] PDOStatement $statement, Stage $stage): array|false
    {
        $this->gate($stage);
        $row = $this->driverCall($statement, static fn(): mixed => $statement->fetch(PDO::FETCH_NUM));
        if ($row === false) {
            $this->gate($stage);
            if ($statement->errorCode() !== '00000') {
                throw $this->unacknowledged($statement, $stage, 'The matched mutation cursor did not reach confirmed EOF.');
            }

            return false;
        }

        return $row;
    }

    /**
     * Proves cursor release without replacing an earlier execution failure.
     *
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    private function withinCursor(
        #[SensitiveParameter]
        PDOStatement $statement,
        Stage $stage,
        #[SensitiveParameter]
        Closure $operation,
    ): mixed {
        $this->cursorReleased = false;
        $first = null;

        try {
            return $operation();
        } catch (Throwable $failure) {
            $first = $failure;

            throw $failure;
        } finally {
            if ($this->transportUsable) {
                try {
                    $this->gate($stage);
                    if (!$this->driverCall($statement, static fn(): bool => $statement->closeCursor())) {
                        throw $this->unacknowledged($statement, $stage, 'The matched mutation cursor could not be released.');
                    }
                    $this->cursorReleased = true;
                } catch (Throwable $failure) {
                    if ($first === null) {
                        throw $failure;
                    }
                }
            }
        }
    }

    /** @param array{?string, ?int} $evidence */
    private function noteTransportEvidence(array $evidence): void
    {
        [$sqlState, $driverCode] = $evidence;
        if (($sqlState !== null && str_starts_with($sqlState, '08'))
            || in_array($driverCode, [2002, 2003, 2006, 2013, 2014, 2055, 4031], true)
        ) {
            $this->transportUsable = false;
        }
    }

    private function driverThrowsExceptions(): bool
    {
        try {
            return $this->pdo(Stage::Probe)->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_EXCEPTION;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Preserves thrown PDO diagnostics only in exception mode and when they match the emitting handle.
     *
     * @template T
     * @param Closure(): T $call
     * @return T
     */
    private function driverCall(
        #[SensitiveParameter]
        PDO|PDOStatement $handle,
        #[SensitiveParameter]
        Closure $call,
    ): mixed {
        try {
            return $call();
        } catch (Throwable $failure) {
            // Even a Host warning handler can interrupt a driver call that lost its transport.
            $evidence = $this->readEvidence($handle);
            $this->noteTransportEvidence($evidence);
            if ($failure instanceof PDOException
                && $this->driverThrowsExceptions()
                && $evidence !== [null, null]
                && $evidence === self::sanitizeEvidence($failure->errorInfo ?? [])
            ) {
                $this->recordEvidence($failure, $evidence);
            }

            throw $failure;
        }
    }

    private function unacknowledged(
        #[SensitiveParameter]
        PDO|PDOStatement $handle,
        Stage $stage,
        string $message,
    ): MatchedMutationExecutionException {
        $evidence = $this->readEvidence($handle);
        $this->noteTransportEvidence($evidence);
        $exception = new MatchedMutationExecutionException($message, $stage, ...$evidence);
        $this->recordEvidence($exception, $evidence);

        return $exception;
    }

    /** @return array{?string, ?int} */
    private function readEvidence(#[SensitiveParameter] PDO|PDOStatement $handle): array
    {
        try {
            $this->gate(Stage::Probe);

            return self::sanitizeEvidence($handle->errorInfo());
        } catch (Throwable) {
            // Diagnostic acquisition must not hide the first failure.
            return [null, null];
        }
    }

    /**
     * @param array<array-key, mixed> $info
     * @return array{?string, ?int}
     */
    private static function sanitizeEvidence(#[SensitiveParameter] array $info): array
    {
        $state = $info[0] ?? null;
        if (!is_string($state) || $state === '00000' || preg_match('/\A[0-9A-Z]{5}\z/', $state) !== 1) {
            return [null, null];
        }
        $code = $info[1] ?? null;
        if (is_string($code) && (string) (int) $code === $code) {
            $code = (int) $code;
        }

        return [$state, is_int($code) ? $code : null];
    }

    /** @param array{?string, ?int} $evidence */
    private function recordEvidence(Throwable $failure, array $evidence): void
    {
        if ($this->diagnosedFailure === null) {
            $this->diagnosedFailure = $failure;
            $this->driverEvidence = $evidence;
        }
    }
}
