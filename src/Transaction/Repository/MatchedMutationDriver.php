<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Closure;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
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
    private readonly MatchedMutationConnectionHandle $pdoHandle;
    private bool $cursorReleased = true;
    private bool $transportUsable = true;
    private ?Throwable $diagnosedFailure = null;
    /** @var array{?string, ?int} */
    private array $driverEvidence = [null, null];
    /** The error mode actually read immediately before the intended target UPDATE execute; bound path only. */
    private ?int $preUpdateMode = null;

    /**
     * @param (Closure(): bool)|null $gate Memory-only authority check of a bound attempt. Null keeps every unbound
     *     path exactly as published. When set, it runs before each PDO or statement interaction, including attribute
     *     reads, cursor release and diagnostic reads, and a false answer stops that interaction.
     */
    public function __construct(
        #[SensitiveParameter]
        private readonly PDO $pdo,
        private readonly ?Closure $gate = null,
        private readonly ?MatchedMutationFailureRecorder $recorder = null,
    ) {
        $this->pdoHandle = new MatchedMutationConnectionHandle($pdo);
    }

    /** Memory-only: no driver call, no SQL, no probe. */
    private function gate(Stage $stage): void
    {
        if (! $this->gateOpen()) {
            throw $this->detected(new MatchedMutationExecutionException('The matched mutation authority is no longer current.', $stage), Site::AuthorityGate);
        }
    }

    /** The memory-only gate answer without recording anything, for diagnostic reads whose failure is swallowed. */
    private function gateOpen(): bool
    {
        return $this->gate === null || ($this->gate)();
    }

    /**
     * Records a Throwable the library itself created at this actual check, on the bound path only.
     *
     * @template T of Throwable
     * @param T $failure
     * @return T
     */
    private function detected(Throwable $failure, Site $site): Throwable
    {
        $this->recorder?->record($failure, Source::LibraryDetected, $site);

        return $failure;
    }

    /**
     * Runs one external PDO or statement call that has no driver-evidence capture. A Throwable it throws is
     * recorded as thrown by exactly that call and rethrown unchanged.
     *
     * @template T
     * @param Closure(): T $call
     * @return T
     */
    private function external(Site $site, Closure $call): mixed
    {
        try {
            return $call();
        } catch (Throwable $failure) {
            $this->recorder?->record($failure, Source::ExternalCallThrew, $site);

            throw $failure;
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
     * @param MatchedMutationFailureRecorder|null $recorder Bound path only: records where a Throwable of this check occurred.
     */
    public static function eligibleForIdentity(#[SensitiveParameter] PDO $pdo, ?Closure $gate = null, ?MatchedMutationFailureRecorder $recorder = null): bool
    {
        return self::eligibleThrough(
            $pdo::class === PDO::class || $pdo::class === \Pdo\Mysql::class,
            self::attributeReader($pdo, $gate, $recorder),
        );
    }

    /**
     * The gated attribute read of {@see eligibleForIdentity()} as a closure, so a caller can run the predicate
     * without the raw PDO appearing as an argument of any library frame.
     *
     * @param (Closure(): bool)|null $gate
     * @return Closure(int): mixed
     */
    public static function attributeReader(#[SensitiveParameter] PDO $pdo, ?Closure $gate = null, ?MatchedMutationFailureRecorder $recorder = null): Closure
    {
        return static function (int $attribute) use ($pdo, $gate, $recorder): mixed {
            if ($gate !== null && ! $gate()) {
                $refusal = new MatchedMutationExecutionException('The matched mutation authority is no longer current.', Stage::Admission);
                $recorder?->record($refusal, Source::LibraryDetected, Site::AuthorityGate);

                throw $refusal;
            }

            try {
                return $pdo->getAttribute($attribute);
            } catch (Throwable $failure) {
                $recorder?->record($failure, Source::ExternalCallThrew, Site::AdmissionDriverAttribute);

                throw $failure;
            }
        };
    }

    /**
     * @param bool $exactClass Whether the connection is exactly PDO or Pdo\Mysql; decided without any driver call.
     * @param Closure(int): mixed $read
     */
    public static function eligibleThrough(bool $exactClass, Closure $read): bool
    {
        return $exactClass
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
            && $this->external(Site::SessionProbeAttribute, fn(): mixed => $this->pdo($stage)->getAttribute(PDO::ATTR_ORACLE_NULLS)) === PDO::NULL_EMPTY_STRING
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
            throw $this->detected(new MatchedMutationExecutionException('Unable to verify the matched mutation session.', $stage), Site::SessionProbeValidation);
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
            throw $this->detected(new MatchedMutationExecutionException('Unable to verify the matched mutation transaction defaults.', $stage), Site::SessionProbeValidation);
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

        return [$session, $this->external(Site::SessionProbeActivity, fn(): bool => $this->pdo($stage)->inTransaction())];
    }

    /** A local hint used only to distinguish a loss of Host activity after a fresh probe. */
    public function activityHint(): bool
    {
        return $this->external(Site::SessionProbeActivity, fn(): bool => $this->pdo(Stage::Probe)->inTransaction());
    }

    /** Sends package-owned control SQL, recording driver evidence before any later call. */
    public function control(string $sql, Stage $stage): void
    {
        $this->gate($stage);
        if ($this->driverCall($this->pdoHandle, fn(): int|false => $this->pdo->exec($sql), Site::TransactionControl) === false) {
            throw $this->unacknowledged($this->pdoHandle, $stage, 'The matched mutation transaction command was not acknowledged.', Site::TransactionControl);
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
        $statement = $this->prepare($sql, Stage::Read, Site::TargetReadPrepare);

        return $this->withinCursor($statement, Stage::Read, Site::TargetReadCursorRelease, function () use ($statement, $target): bool {
            foreach ($target->bindings() as $parameter => $value) {
                $this->bind($statement, $parameter, $value, Stage::Read, Site::TargetReadBind);
            }
            $this->execute($statement, Stage::Read, Site::TargetReadExecute);
            $row = $this->fetch($statement, Stage::Read, Site::TargetReadFetch, Site::TargetReadErrorCode);
            if ($row === false) {
                return false;
            }
            $emptyBecomesNull = !$target->isLegacy()
                && $this->external(Site::TargetReadAttribute, fn(): mixed => $this->pdo(Stage::Read)->getAttribute(PDO::ATTR_ORACLE_NULLS)) === PDO::NULL_EMPTY_STRING;
            try {
                $target->verifyRow($row, $emptyBecomesNull);
            } catch (MatchedMutationExecutionException $mismatch) {
                throw $this->detected($mismatch, Site::TargetReadValidation);
            }
            if ($this->fetch($statement, Stage::Read, Site::TargetReadFetch, Site::TargetReadErrorCode) !== false) {
                throw $this->detected(new MatchedMutationExecutionException('The locking read returned more than one target.', Stage::Read), Site::TargetReadValidation);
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
        $diagnostic = $guardCountedDiagnostics ? $this->prepare('SHOW COUNT(*) WARNINGS', Stage::Update, Site::DiagnosticPrepare) : null;
        $statement = $this->prepare($sql, Stage::Update, Site::TargetUpdatePrepare);
        $this->withinCursor($statement, Stage::Update, Site::TargetUpdateCursorRelease, function () use ($statement, $bindings, $target, $beforeDispatch): void {
            foreach ($bindings as $parameter => $value) {
                $this->bind($statement, $parameter, $value, Stage::Update, Site::TargetUpdateBind);
            }
            foreach ($target->bindings() as $parameter => $value) {
                $this->bind($statement, $parameter, $value, Stage::Update, Site::TargetUpdateBind);
            }
            // Gate, then (bound path only) the actual error-mode read and a second gate, then marker, then execute with
            // no further gate in between: a rejection or a failed mode read must never be recorded after the possible-dispatch
            // marker, and nothing may be marked for a statement that was never sent.
            $this->gate(Stage::Update);
            if ($this->recorder !== null) {
                $mode = $this->external(Site::TargetUpdateErrorMode, fn(): mixed => $this->pdo->getAttribute(PDO::ATTR_ERRMODE));
                $this->preUpdateMode = in_array($mode, [PDO::ERRMODE_SILENT, PDO::ERRMODE_WARNING, PDO::ERRMODE_EXCEPTION], true) ? $mode : null;
                // The mode read is itself a driver interaction: authority must still be current right before dispatch.
                $this->gate(Stage::Update);
            }
            $beforeDispatch();
            $this->execute($statement, Stage::Update, Site::TargetUpdateExecute, false);
            $this->gate(Stage::Update);
            if (!in_array($this->external(Site::TargetUpdateRowCount, static fn(): int => $statement->rowCount()), [0, 1], true)) {
                throw $this->detected(new MatchedMutationExecutionException('The matched UPDATE returned an out-of-contract row count.', Stage::Update), Site::TargetUpdateRowCount);
            }
        });
        if ($diagnostic !== null) {
            $this->requireZeroDiagnostics($diagnostic);
        }
    }

    /** Count only; no details, classification, coercion or invented driver evidence. */
    private function requireZeroDiagnostics(#[SensitiveParameter] MatchedMutationStatementHandle $statement): void
    {
        $zero = $this->withinCursor($statement, Stage::Update, Site::DiagnosticCursorRelease, function () use ($statement): bool {
            $this->execute($statement, Stage::Update, Site::DiagnosticExecute);
            $row = $this->fetch($statement, Stage::Update, Site::DiagnosticFetch, Site::DiagnosticErrorCode);
            if ($row === false || count($row) !== 1) {
                throw $this->detected(new MatchedMutationExecutionException('The matched UPDATE diagnostic count could not be verified.', Stage::Update), Site::DiagnosticValidation);
            }
            $count = $row[0];
            if ((!is_int($count) || $count < 0)
                && (!is_string($count) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $count) !== 1)
            ) {
                throw $this->detected(new MatchedMutationExecutionException('The matched UPDATE diagnostic count could not be verified.', Stage::Update), Site::DiagnosticValidation);
            }
            if ($this->fetch($statement, Stage::Update, Site::DiagnosticFetch, Site::DiagnosticErrorCode) !== false) {
                throw $this->detected(new MatchedMutationExecutionException('The matched UPDATE diagnostic count returned more than one row.', Stage::Update), Site::DiagnosticValidation);
            }

            return $count === 0 || $count === '0';
        });
        if (!$zero) {
            throw $this->detected(new MatchedMutationExecutionException('The guarded non-strict UPDATE produced counted diagnostics; inspect settlement before further connection use.', Stage::Update), Site::DiagnosticValidation);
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
        $statement = $this->driverCall($this->pdoHandle, fn(): PDOStatement|false => $this->pdo->query($sql), Site::SessionProbeQuery);
        if ($statement === false) {
            throw $this->unacknowledged($this->pdoHandle, $stage, 'The matched mutation session probe was not acknowledged.', Site::SessionProbeQuery);
        }

        $statement = new MatchedMutationStatementHandle($statement);

        return $this->withinCursor($statement, $stage, Site::SessionProbeCursorRelease, function () use ($statement, $stage): array {
            $row = $this->fetch($statement, $stage, Site::SessionProbeFetch, Site::SessionProbeErrorCode);
            if ($row === false || $this->fetch($statement, $stage, Site::SessionProbeFetch, Site::SessionProbeErrorCode) !== false) {
                throw $this->detected(new MatchedMutationExecutionException('The matched mutation session probe returned an invalid result.', $stage), Site::SessionProbeValidation);
            }

            return $row;
        });
    }

    private function prepare(string $sql, Stage $stage, Site $site): MatchedMutationStatementHandle
    {
        $this->gate($stage);
        $statement = $this->driverCall($this->pdoHandle, fn(): PDOStatement|false => $this->pdo->prepare($sql), $site);
        if ($statement === false) {
            throw $this->unacknowledged($this->pdoHandle, $stage, 'The matched mutation statement could not be prepared.', $site);
        }

        return new MatchedMutationStatementHandle($statement);
    }

    private function bind(
        #[SensitiveParameter]
        MatchedMutationStatementHandle $statement,
        string $parameter,
        #[SensitiveParameter]
        int|string|bool|null $value,
        Stage $stage,
        Site $site,
    ): void {
        $type = match (true) {
            is_int($value) => PDO::PARAM_INT,
            is_string($value) => PDO::PARAM_STR,
            is_bool($value) => PDO::PARAM_BOOL,
            $value === null => PDO::PARAM_NULL,
        };

        $this->gate($stage);
        if (!$this->driverCall($statement, static fn(): bool => $statement->bindValue($parameter, $value, $type), $site)) {
            throw $this->unacknowledged($statement, $stage, 'The matched mutation parameter could not be bound.', $site);
        }
    }

    /**
     * Executes a prepared statement. With $gated false the caller has already
     * passed the authority gate for this stage. The target UPDATE path orders
     * that as: final gate, then the possible-dispatch marker ($beforeDispatch,
     * registered by the caller), then this actual execute, with no further gate
     * and no other driver interaction between the marker and the execute. The
     * marker only records that a dispatch may follow; it is not a new
     * authorization. The flag is a dispatch precondition, not an independent
     * permission to use the connection. A statement that the driver did not
     * acknowledge is an unacknowledged failure.
     */
    private function execute(#[SensitiveParameter] MatchedMutationStatementHandle $statement, Stage $stage, Site $site, bool $gated = true): void
    {
        if ($gated) {
            $this->gate($stage);
        }
        if (!$this->driverCall($statement, static fn(): bool => $statement->execute(), $site)) {
            throw $this->unacknowledged($statement, $stage, 'The matched mutation statement was not acknowledged.', $site);
        }
    }

    /** @return list<mixed>|false */
    private function fetch(#[SensitiveParameter] MatchedMutationStatementHandle $statement, Stage $stage, Site $fetchSite, Site $errorCodeSite): array|false
    {
        $this->gate($stage);
        $row = $this->driverCall($statement, static fn(): mixed => $statement->fetchNum(), $fetchSite);
        if ($row === false) {
            $this->gate($stage);
            $code = $this->external($errorCodeSite, static fn(): ?string => $statement->errorCode());
            if ($code !== '00000') {
                // Only a well formed SQLSTATE outside the success, warning and no-data classes (00, 01, 02) establishes
                // that the driver reported a failed fetch; anything else proves nothing about the source, so it is a
                // library refusal of unproven EOF.
                $established = is_string($code) && preg_match('/\A(?!0[0-2])[0-9A-Z]{5}\z/', $code) === 1;
                throw $this->unacknowledged(
                    $statement,
                    $stage,
                    'The matched mutation cursor did not reach confirmed EOF.',
                    $fetchSite,
                    $established ? null : self::validationSiteOf($fetchSite),
                    $established ? $code : null,
                );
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
        MatchedMutationStatementHandle $statement,
        Stage $stage,
        Site $cursorSite,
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
                    if (!$this->driverCall($statement, static fn(): bool => $statement->closeCursor(), $cursorSite)) {
                        throw $this->unacknowledged($statement, $stage, 'The matched mutation cursor could not be released.', $cursorSite);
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

    /**
     * Best-effort observation of whether the driver reports failures by
     * exception, used only to decide if thrown diagnostics may be trusted. It
     * needs a gate that is open (a refused gate is not recorded here) and any
     * Throwable while reading the mode yields false. It is not a permission to
     * use the connection and never replaces the failure being diagnosed.
     */
    private function driverThrowsExceptions(): bool
    {
        try {
            // A refused gate here is swallowed diagnostic acquisition, so it is not recorded as a failure.
            return $this->gateOpen() && $this->pdo->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_EXCEPTION;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Preserves thrown PDO diagnostics only in exception mode and when they match the emitting handle. On the
     * bound path it also records the actual call that threw, with the codes verified by the same proof. For the
     * intended target UPDATE execute it additionally decides the E1 duplicate predicate.
     *
     * @template T
     * @param Closure(): T $call
     * @return T
     */
    private function driverCall(
        #[SensitiveParameter]
        MatchedMutationHandle $handle,
        #[SensitiveParameter]
        Closure $call,
        Site $site,
    ): mixed {
        try {
            return $call();
        } catch (Throwable $failure) {
            // Even a Host warning handler can interrupt a driver call that lost its transport.
            $evidence = $this->readEvidence($handle);
            $this->noteTransportEvidence($evidence);
            $verified = $failure instanceof PDOException
                && $this->driverThrowsExceptions()
                && $evidence !== [null, null]
                && $evidence === self::sanitizeEvidence(self::thrownErrorInfo($failure));
            if ($verified) {
                $this->recordEvidence($failure, $evidence);
            }
            // The new proof is accepted only if this authority is still current once the capture completed.
            $this->recordThrown($failure, $site, $verified && ($this->recorder === null || $this->gateOpen()), $evidence);

            throw $failure;
        }
    }

    /**
     * The diagnostic an external PDOException carries, best effort. The property of an extensible Host class may be
     * unset behind a throwing accessor: a secondary failure while reading it must never replace the first Throwable,
     * so it only means that the corroboration cannot be obtained safely.
     *
     * @return array<array-key, mixed>
     */
    private static function thrownErrorInfo(#[SensitiveParameter] PDOException $failure): array
    {
        try {
            return $failure->errorInfo ?? [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Bound path only. Codes are reported only when verified. At the intended target UPDATE execute they also
     * require the pre-call exception mode actually read before dispatch: a Throwable thrown under WARNING or
     * SILENT, or under an unknown mode, remains an external one and never verifies a conflict.
     *
     * @param array{?string, ?int} $evidence
     */
    private function recordThrown(Throwable $failure, Site $site, bool $verified, array $evidence): void
    {
        if ($this->recorder === null) {
            return;
        }
        $isExecute = $site === Site::TargetUpdateExecute;
        $mode = $isExecute ? $this->preUpdateMode : null;
        $reportable = $verified && (! $isExecute || $mode === PDO::ERRMODE_EXCEPTION);
        $this->recorder->record(
            $failure,
            Source::ExternalCallThrew,
            $site,
            $mode,
            $reportable ? $evidence[0] : null,
            $reportable ? $evidence[1] : null,
            $isExecute && $reportable && $evidence === ['23000', 1062],
        );
    }

    /**
     * @param ?Site $validationSite When set, the failure is a library refusal of unproven evidence at that site, not a driver failure.
     * @param ?string $reportedState The SQLSTATE the driver reported by its own error code, which fresh evidence must not contradict.
     */
    private function unacknowledged(
        #[SensitiveParameter]
        MatchedMutationHandle $handle,
        Stage $stage,
        string $message,
        Site $site,
        ?Site $validationSite = null,
        ?string $reportedState = null,
    ): MatchedMutationExecutionException {
        $evidence = $this->readEvidence($handle);
        $this->noteTransportEvidence($evidence);
        $exception = new MatchedMutationExecutionException($message, $stage, ...$evidence);
        $this->recordEvidence($exception, $evidence);
        if ($this->recorder !== null) {
            if ($validationSite !== null) {
                $this->recorder->record($exception, Source::LibraryDetected, $validationSite);

                return $exception;
            }
            // Authority must still be current when the proof completes, and a contradicting code is no proof.
            $live = $this->gateOpen() && ($reportedState === null || $evidence[0] === $reportedState);
            $proof = $live ? $evidence : [null, null];
            $isExecute = $site === Site::TargetUpdateExecute;
            $this->recorder->record(
                $exception,
                Source::DriverReturnedFailure,
                $site,
                $isExecute ? $this->preUpdateMode : null,
                $proof[0],
                $proof[1],
                $isExecute && $proof === ['23000', 1062],
            );
        }

        return $exception;
    }

    private static function validationSiteOf(Site $fetchSite): Site
    {
        return match ($fetchSite) {
            Site::SessionProbeFetch => Site::SessionProbeValidation,
            Site::DiagnosticFetch => Site::DiagnosticValidation,
            default => Site::TargetReadValidation,
        };
    }

    /** @return array{?string, ?int} */
    private function readEvidence(#[SensitiveParameter] MatchedMutationHandle $handle): array
    {
        try {
            if (! $this->gateOpen()) {
                return [null, null];
            }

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
