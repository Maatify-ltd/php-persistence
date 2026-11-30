<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Repository;

use PDO;
use PDOStatement;
use Pdo\Mysql;

/**
 * @internal Holds the Host PDO so library helper frames carry this holder,
 * not the driver, as an ordinary argument. A PDO or statement call that
 * reports failure by return value records the failing object's errorInfo()
 * at that call; no other driver behavior is added.
 */
final class PaginationConnection
{
    private readonly PaginationDriverFacts $facts;

    /** @param bool $captureFacts Records failure facts at holder calls; enabled only by the page read attempt. */
    public function __construct(private readonly PDO $pdo, bool $captureFacts = false)
    {
        $this->facts = new PaginationDriverFacts($captureFacts);
    }

    /** Whether the object is exactly PDO or Pdo\Mysql. No driver call is made. */
    public function isExactNativeClass(): bool
    {
        return $this->pdo::class === PDO::class || $this->pdo::class === Mysql::class;
    }

    public function attribute(int $attribute): mixed
    {
        $this->facts->clear();

        return $this->pdo->getAttribute($attribute);
    }

    public function inTransaction(): bool
    {
        $this->facts->clear();

        return $this->pdo->inTransaction();
    }

    /** Returns null when the driver reports a failed prepare without throwing. */
    public function prepare(string $sql): ?PaginationStatement
    {
        $this->facts->clear();
        $statement = $this->pdo->prepare($sql);

        return $this->statement($statement);
    }

    /** Returns null when the driver reports a failed query without throwing. */
    public function query(string $sql): ?PaginationStatement
    {
        $this->facts->clear();
        $statement = $this->pdo->query($sql);

        return $this->statement($statement);
    }

    public function exec(string $sql): int|false
    {
        $this->facts->clear();
        $result = $this->pdo->exec($sql);
        if ($result === false && $this->facts->enabled()) {
            $this->facts->capture($this->pdo->errorInfo());
        }

        return $result;
    }

    /**
     * The SQLSTATE and numeric code of the most recent holder call on this
     * connection or its statements, only when that call reported failure by
     * return value. Otherwise both are null. Read locally without SQL.
     *
     * @return array{?string, ?int}
     */
    public function failureFacts(): array
    {
        return $this->facts->current();
    }

    private function statement(PDOStatement|false $statement): ?PaginationStatement
    {
        if (! $statement instanceof PDOStatement) {
            if ($this->facts->enabled()) {
                $this->facts->capture($this->pdo->errorInfo());
            }

            return null;
        }

        return new PaginationStatement($statement, $this->facts);
    }
}
