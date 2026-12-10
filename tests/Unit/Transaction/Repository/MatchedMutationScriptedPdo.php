<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use Pdo\Mysql;
use Throwable;

/** Deterministic simulated PDO protocol for the internal transaction execution boundary. */
final class MatchedMutationScriptedPdo extends PDO
{
    /** @var list<string> */
    public array $calls = [];

    /** @var list<string> Driver operations and `inTransaction` hints in the order the code under test reached them. */
    public array $trace = [];

    /** @var list<string> */
    public array $controlSql = [];

    /** @var list<string> */
    public array $controls = [];

    /** @var list<string> */
    public array $workloadSql = [];

    /** @var array<string, MatchedMutationScriptedStatement> */
    public array $workloadStatements = [];

    /** @var array<string, Throwable|false> Fail by operation name or name suffixed with its 1-based occurrence. */
    public array $faults = [];

    /** @var array<string, list<int|string|null>> */
    public array $sessionValues = [];

    /** @var list<string> */
    public array $hostLossAt = [];

    /** @var list<string> Events after which a Host transaction appears on an idle session. */
    public array $hostStartAt = [];

    /** @var list<list<mixed>> */
    public array $rows = [[7]];

    /** @var list<list<mixed>> */
    public array $warningRows = [[0]];
    public string $sqlMode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

    /** Diagnostic reads (errorInfo/errorCode) on this connection or any of its statements. */
    public int $diagnosticReads = 0;

    /** Times the locking read's statement was asked for its error code after an unsuccessful fetch. */
    public int $readErrorCodeChecks = 0;

    /** @var list<string> Every statement errorCode() call by statement name, including configured answers and faults. Additive test seam. */
    public array $errorCodeLog = [];

    /** Attribute reads on this connection. */
    public int $attributeReads = 0;

    /** `rowCount()` reads on its statements. */
    public int $rowCountReads = 0;

    public int $affected = 1;
    public int $autocommit = 1;
    public string $version = '8.4.13';
    public string $isolation = 'REPEATABLE-READ';
    public int $readOnly = 0;
    public int $errorMode = PDO::ERRMODE_SILENT;
    public int $oracleNulls = PDO::NULL_NATURAL;

    /** @var array{string, int, string} */
    public array $diagnostic = ['HY000', 2013, 'pdo diagnostic must not leak'];

    /** @var array<string, array{string, int, string|null}> */
    public array $handleDiagnostics = [];
    public bool $reportDiagnosticOnThrow = true;
    /** @var array{string, int, string|null}|null */
    public ?array $thrownDiagnostic = null;

    /** @var array<int, Throwable> Attribute reads that throw, by PDO attribute constant. Additive test seam. */
    public array $attributeFaults = [];

    /** @var list<int> Every attribute read, in order. Additive test seam. */
    public array $attributeLog = [];

    /** @var array{string, int, string|null} What a failed workload statement reports through errorInfo (default: duplicate key). */
    public array $failedStatementDiagnostic = ['23000', 1062, 'statement diagnostic must not leak'];

    /** @var array<string, Throwable> Statement errorCode() calls that throw, by statement name. Additive test seam. */
    public array $errorCodeFaults = [];

    /** @var array{string, int|null, string|null}|null Diagnostic reported by the connection handle only. Additive test seam. */
    public ?array $pdoErrorInfo = null;

    /** @var array{string, int|null, string|null}|null Diagnostic reported by every statement handle only. Additive test seam. */
    public ?array $statementErrorInfo = null;

    /** @var array<string, array{string, int|null, string|null}> Diagnostic reported by the statement of this name only. Additive test seam. */
    public array $statementErrorInfoByName = [];

    /** Throws from every errorInfo() read when set. Additive test seam. */
    public ?Throwable $errorInfoFault = null;

    /** @var (\Closure(): void)|null Runs inside every diagnostic read, after it started and before it answers. */
    public ?\Closure $onDiagnostic = null;

    /** @var array<string, string|null> Statement errorCode() answers by statement name. Additive test seam. */
    public array $errorCodeValues = [];

    /** @var array<string, list<list<mixed>>> Rows a table-free probe returns, by probe name. Additive test seam. */
    public array $queryRows = [];

    /** Throws from rowCount() when set. Additive test seam. */
    public ?Throwable $rowCountFault = null;

    /** Throws from inTransaction() on the given 1-based hint occurrence. Additive test seam. */
    public ?Throwable $hintFault = null;
    public int $hintFaultAt = 0;

    /** @var (callable(string): void)|null Runs when an event is reached, before its fault is applied. Additive test seam. */
    public $onEvent = null;

    private int $hints = 0;
    private bool $failed = false;
    private ?string $latestControl = null;

    /** @var array<string, int> */
    private array $occurrences = [];

    public function __construct(public bool $active = false) {}

    /** @return bool|int|string|list<class-string<PDOStatement>> */
    public function getAttribute(int $attribute): array|bool|int|string
    {
        ++$this->attributeReads;
        $this->attributeLog[] = $attribute;
        if (isset($this->attributeFaults[$attribute])) {
            throw $this->attributeFaults[$attribute];
        }

        return match ($attribute) {
            PDO::ATTR_DRIVER_NAME => 'mysql',
            PDO::ATTR_PERSISTENT, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STATEMENT_CLASS => [PDOStatement::class],
            PDO::ATTR_ERRMODE => $this->errorMode,
            PDO::ATTR_ORACLE_NULLS => $this->oracleNulls,
            Mysql::ATTR_USE_BUFFERED_QUERY => true,
            default => throw new LogicException("Unexpected tested attribute $attribute."),
        };
    }

    public function inTransaction(): bool
    {
        $this->trace[] = 'hint';
        if ($this->hintFault !== null && ++$this->hints === $this->hintFaultAt) {
            throw $this->hintFault;
        }

        return $this->active;
    }

    /**
     * Accepts only the library's transaction-control statements and records
     * them in the control ledger; any other statement is an unexpected control
     * and throws a LogicException. Every accepted control goes through fault(),
     * which first records the call, runs the optional onEvent callback and
     * applies the scripted hostLossAt and hostStartAt changes to the simulated
     * activity, and only then resolves the scripted fault. A scripted fault that
     * is false makes the control report failure by returning false, as a driver
     * that reports without throwing, and a scripted Throwable is thrown. Those
     * callbacks and host-change points can therefore alter the activity at a
     * fault point regardless of the control. Without a fault the simulated
     * activity then changes only for BEGIN, COMMIT and ROLLBACK (savepoint
     * statements leave it unchanged), on top of any such scripted change. It
     * models no server.
     */
    public function exec(string $statement): int|false
    {
        $this->controlSql[] = $statement;
        $control = match (true) {
            $statement === 'START TRANSACTION READ WRITE' => 'begin',
            $statement === 'COMMIT AND NO CHAIN NO RELEASE' => 'commit',
            $statement === 'ROLLBACK AND NO CHAIN NO RELEASE' => 'rollback',
            str_starts_with($statement, 'SAVEPOINT ') => 'savepoint',
            str_starts_with($statement, 'ROLLBACK TO SAVEPOINT ') => 'rollback-to',
            str_starts_with($statement, 'RELEASE SAVEPOINT ') => 'release',
            default => $this->unsupportedControl($statement),
        };
        $this->controls[] = $control;
        $this->latestControl = $control;
        if ($this->failed = $this->fault($control)) {
            return false;
        }

        if ($control === 'begin') {
            $this->active = true;
        } elseif ($control === 'commit' || $control === 'rollback') {
            $this->active = false;
        }

        return 0;
    }

    public function beginTransaction(): bool
    {
        $this->unsupportedControl('PDO::beginTransaction');
    }

    public function commit(): bool
    {
        $this->unsupportedControl('PDO::commit');
    }

    public function rollBack(): bool
    {
        $this->unsupportedControl('PDO::rollBack');
    }

    private function unsupportedControl(string $attempt): never
    {
        $this->controls[] = $attempt;

        throw new LogicException("Unexpected control $attempt.");
    }

    /**
     * Answers only the known session probes and the Host's own trusted resource
     * and read statements; any other query is an unexpected probe and throws.
     * The call goes through fault() first, so the same onEvent callback and
     * hostLossAt and hostStartAt changes apply at this fault point. A scripted
     * fault for that probe that is false returns false, and a scripted
     * Throwable is thrown. Otherwise it returns a scripted statement. The rows
     * are chosen in this order: the per-probe queryRows override for the probe
     * name, if any, wins; only without one are the rows built from the
     * per-occurrence sessionValues entry, falling back to the simulated session
     * defaults. It never reaches a server.
     */
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $name = match (true) {
            $query === 'SELECT CONNECTION_ID()' => 'id',
            str_starts_with($query, 'SELECT CONNECTION_ID(),') => 'probe',
            $query === 'SELECT @@SESSION.sql_mode IS NOT NULL, LENGTH(@@SESSION.sql_mode)' => 'empty-mode',
            str_starts_with($query, 'SELECT @@SESSION.transaction_isolation'),
            str_starts_with($query, 'SELECT @@SESSION.tx_isolation') => 'isolation',
            // A Host's own trusted resource statement inside hostWork or a cleanup (never sent by the library). Test seam.
            str_starts_with($query, 'SELECT GET_LOCK('), str_starts_with($query, 'SELECT RELEASE_LOCK(') => 'lock',
            // A Host's own trusted read-only decision inside hostWork, before any matched operation. Test seam.
            str_starts_with($query, 'SELECT v FROM ') => 'hostread',
            default => throw new LogicException("Unexpected probe $query."),
        };
        if ($this->failed = $this->fault("query:$name")) {
            return false;
        }

        $values = $this->sessionValues["$name:" . $this->occurrences["query:$name"]] ?? match ($name) {
            'probe' => [14, $this->autocommit, $this->version, $this->sqlMode, 1, 1],
            'isolation' => [$this->isolation, $this->readOnly],
            'id' => [14],
            'empty-mode' => [1, 0],
            'lock' => [1],
            'hostread' => [7],
        };

        return new MatchedMutationScriptedStatement($this, $name, $this->queryRows[$name] ?? [$values]);
    }

    /** @param array<int, mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->workloadSql[] = $query;
        $name = match (true) {
            str_starts_with($query, 'SELECT ') => 'read',
            str_starts_with($query, 'UPDATE ') => 'update',
            $query === 'SHOW COUNT(*) WARNINGS' => 'warnings',
            default => throw new LogicException("Unexpected workload $query."),
        };
        if ($this->failed = $this->fault("prepare:$name")) {
            return false;
        }

        $this->workloadStatements[$name] = new MatchedMutationScriptedStatement(
            $this,
            $name,
            match ($name) {
                'read' => $this->rows, 'warnings' => $this->warningRows, default => [],
            },
            $this->affected,
        );

        return $this->workloadStatements[$name];
    }

    /** @return array{string, int|null, string|null} */
    public function errorInfo(): array
    {
        ++$this->diagnosticReads;
        if ($this->onDiagnostic !== null) {
            ($this->onDiagnostic)();
        }
        if ($this->errorInfoFault !== null) {
            throw $this->errorInfoFault;
        }

        return $this->pdoErrorInfo ?? $this->thrownDiagnostic ?? ($this->failed ? $this->diagnostic : ['00000', null, null]);
    }

    public function errorCode(): string
    {
        return $this->errorInfo()[0];
    }

    /** Records each driver operation and injects a fault only at its scripted point. */
    public function fault(string $name): bool
    {
        $this->calls[] = $name;
        $this->trace[] = $name;
        $this->thrownDiagnostic = null;
        $occurrence = $this->occurrences[$name] = ($this->occurrences[$name] ?? 0) + 1;
        $event = "$name:$occurrence";
        if ($this->onEvent !== null) {
            ($this->onEvent)($event);
        }
        if (in_array($event, $this->hostLossAt, true)) {
            $this->active = false;
        }
        if (in_array($event, $this->hostStartAt, true)) {
            $this->active = true;
        }

        $fault = $this->faults[$event]
            ?? $this->faults["$name after " . $this->latestControl]
            ?? $this->faults[$name]
            ?? null;
        if ($this->reportDiagnosticOnThrow && $fault instanceof PDOException) {
            [$state, $code, $message] = $fault->errorInfo ?? [null, null, null];
            if (is_string($state) && is_int($code)) {
                $this->thrownDiagnostic = [$state, $code, is_string($message) ? $message : null];
            }
        }
        if ($fault instanceof Throwable) {
            $this->thrownDiagnostic = $this->handleDiagnostics[$event] ?? $this->thrownDiagnostic;

            throw $fault;
        }

        return $fault === false;
    }
}
