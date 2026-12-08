<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use PDO;
use PDOStatement;
use RuntimeException;

/** Scripted observer connection: no server, so every read and DDL it sees is simulated. */
final class RootFixtureCleanupObserver extends PDO
{
    /** @var list<string> */
    public array $executed = [];
    public bool $dropFails = false;

    /** @param list<string|false|null|RuntimeException> $reads Answers of successive session reads; none left means still live. */
    public function __construct(private array $reads) {}

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $read = array_shift($this->reads) ?? '1';
        if ($read instanceof RuntimeException) {
            throw $read;
        }
        if ($read === false) {
            return false;
        }

        return new RootFixtureCleanupStatement($read);
    }

    public function exec(string $statement): int
    {
        if ($this->dropFails) {
            throw new RuntimeException('drop failed');
        }
        $this->executed[] = $statement;

        return 0;
    }
}
