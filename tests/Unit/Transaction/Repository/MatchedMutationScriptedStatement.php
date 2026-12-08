<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use PDO;
use PDOStatement;

/** Scripted statement boundary for faults a real server cannot deterministically acknowledge in every phase. */
final class MatchedMutationScriptedStatement extends PDOStatement
{
    private bool $failed = false;

    /** @var array<int|string, array{mixed, int}> */
    public array $bindings = [];

    /** @param list<list<mixed>> $rows */
    public function __construct(
        private readonly MatchedMutationScriptedPdo $pdo,
        private readonly string $name,
        private array $rows,
        private readonly int $count = 0,
    ) {}

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        if ($this->failed = $this->pdo->fault("bind:$this->name")) {
            return false;
        }

        $this->bindings[$param] = [$value, $type];

        return true;
    }

    /** @param array<array-key, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        $this->failed = $this->pdo->fault("execute:$this->name");

        return !$this->failed;
    }

    /** @return list<mixed>|false */
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): array|false
    {
        if ($this->failed = $this->pdo->fault("fetch:$this->name")) {
            return false;
        }

        return array_shift($this->rows) ?? false;
    }

    /**
     * @param mixed ...$args
     *
     * @return list<mixed>
     */
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $this->failed = $this->pdo->fault("fetch:$this->name");
        $rows = $this->rows;
        $this->rows = [];

        return $rows;
    }

    public function rowCount(): int
    {
        ++$this->pdo->rowCountReads;
        if ($this->pdo->rowCountFault !== null) {
            throw $this->pdo->rowCountFault;
        }

        return $this->count;
    }

    public function closeCursor(): bool
    {
        $this->failed = $this->pdo->fault("close:$this->name");

        return !$this->failed;
    }

    /** @return array{string, int|null, string|null} */
    public function errorInfo(): array
    {
        ++$this->pdo->diagnosticReads;
        if ($this->pdo->onDiagnostic !== null) {
            ($this->pdo->onDiagnostic)();
        }
        if ($this->pdo->errorInfoFault !== null) {
            throw $this->pdo->errorInfoFault;
        }

        return $this->pdo->statementErrorInfoByName[$this->name]
            ?? $this->pdo->statementErrorInfo
            ?? $this->pdo->thrownDiagnostic
            ?? ($this->failed ? $this->pdo->failedStatementDiagnostic : ['00000', null, null]);
    }

    public function errorCode(): ?string
    {
        // Additive ledger of every errorCode() call by statement name, before any configured answer or fault.
        $this->pdo->errorCodeLog[] = $this->name;
        if ($this->name === 'read') {
            ++$this->pdo->readErrorCodeChecks;
        }
        if (isset($this->pdo->errorCodeFaults[$this->name])) {
            throw $this->pdo->errorCodeFaults[$this->name];
        }

        if (array_key_exists($this->name, $this->pdo->errorCodeValues)) {
            return $this->pdo->errorCodeValues[$this->name];
        }

        return $this->errorInfo()[0];
    }
}
