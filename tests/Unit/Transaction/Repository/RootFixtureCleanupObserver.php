<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use PDO;
use PDOStatement;
use RuntimeException;

/** Scripted observer connection: no server, so every read, cursor release and DDL it sees is simulated. */
final class RootFixtureCleanupObserver extends PDO
{
    /** @var list<string> Every attempt in order: query, close, ddl. */
    public array $trace = [];

    /** @var list<string> */
    public array $queries = [];
    public int|false $ddlResult = 0;
    public ?RuntimeException $ddlFault = null;

    /**
     * @param list<string|false|RuntimeException|array{mixed, bool|RuntimeException}> $reads Successive reads: a string is
     *        an acknowledged single value, false a failed query, an exception a throwing query, a pair the fetched value
     *        and the cursor release result. None left means a still live session.
     */
    public function __construct(private array $reads) {}

    /** @param list<string|false|RuntimeException|array{mixed, bool|RuntimeException}> $reads */
    public function setReads(array $reads): void
    {
        $this->reads = $reads;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->trace[] = 'query';
        $this->queries[] = $query;
        $read = array_shift($this->reads) ?? '1';
        if ($read instanceof RuntimeException) {
            throw $read;
        }
        if ($read === false) {
            return false;
        }
        [$value, $close] = is_array($read) ? $read : [$read, true];

        return new RootFixtureCleanupStatement($this, $value, $close);
    }

    public function exec(string $statement): int|false
    {
        $this->trace[] = 'ddl';
        if ($this->ddlFault !== null) {
            throw $this->ddlFault;
        }

        return $this->ddlResult;
    }
}
