<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Repository;

use PDO;
use PDOStatement;
use Pdo\Mysql;

/**
 * @internal Holds the Host PDO so library helper frames carry this holder,
 * not the driver, as an ordinary argument. It adds no behavior of its own.
 */
final class PaginationConnection
{
    public function __construct(private readonly PDO $pdo) {}

    /** Whether the object is exactly PDO or Pdo\Mysql. No driver call is made. */
    public function isExactNativeClass(): bool
    {
        return $this->pdo::class === PDO::class || $this->pdo::class === Mysql::class;
    }

    public function attribute(int $attribute): mixed
    {
        return $this->pdo->getAttribute($attribute);
    }

    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    /** Returns null when the driver reports a failed prepare without throwing. */
    public function prepare(string $sql): ?PaginationStatement
    {
        $statement = $this->pdo->prepare($sql);

        return $statement instanceof PDOStatement ? new PaginationStatement($statement) : null;
    }

    /** Returns null when the driver reports a failed query without throwing. */
    public function query(string $sql): ?PaginationStatement
    {
        $statement = $this->pdo->query($sql);

        return $statement instanceof PDOStatement ? new PaginationStatement($statement) : null;
    }

    public function exec(string $sql): int|false
    {
        return $this->pdo->exec($sql);
    }

    /**
     * The driver's last SQLSTATE and numeric code, read locally without SQL.
     *
     * @return array{?string, ?int}
     */
    public function lastErrorFacts(): array
    {
        $info = $this->pdo->errorInfo();

        $state = $info[0] ?? null;
        $code = $info[1] ?? null;

        return [is_string($state) ? $state : null, is_int($code) ? $code : null];
    }
}
