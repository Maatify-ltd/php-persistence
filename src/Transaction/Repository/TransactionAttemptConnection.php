<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use PDO;
use PDOStatement;
use Pdo\Mysql;

/**
 * @internal Holds the Host PDO for the transaction attempt so library frames
 * carry this holder, not the driver, as an ordinary argument. A call that
 * reports failure by return value records the failing object's SQLSTATE and
 * driver code at that call; every later call clears them.
 */
final class TransactionAttemptConnection
{
    /** @var array{?string, ?int} */
    private array $facts = [null, null];

    public function __construct(private readonly PDO $pdo) {}

    /** Whether the object is exactly PDO or Pdo\Mysql. No driver call is made. */
    public function isExactNativeClass(): bool
    {
        return $this->pdo::class === PDO::class || $this->pdo::class === Mysql::class;
    }

    public function attribute(int $attribute): mixed
    {
        $this->facts = [null, null];

        return $this->pdo->getAttribute($attribute);
    }

    public function inTransaction(): bool
    {
        $this->facts = [null, null];

        return $this->pdo->inTransaction();
    }

    public function exec(string $sql): int|false
    {
        $this->facts = [null, null];
        $result = $this->pdo->exec($sql);
        if ($result === false) {
            $this->capture($this->pdo->errorInfo());
        }

        return $result;
    }

    /**
     * Runs a table-free probe, reads every row and releases the cursor before
     * returning. Returns null when the query or the release reports failure.
     *
     * @return list<mixed>|null
     */
    public function rows(string $sql): ?array
    {
        $this->facts = [null, null];
        $statement = $this->pdo->query($sql);
        if (! $statement instanceof PDOStatement) {
            $this->capture($this->pdo->errorInfo());

            return null;
        }
        $rows = $statement->fetchAll(PDO::FETCH_NUM);
        if (! $statement->closeCursor()) {
            $this->capture($statement->errorInfo());

            return null;
        }

        return array_values($rows);
    }

    /**
     * The SQLSTATE and numeric code of the most recent call, only when that
     * call reported failure by return value. Read locally without SQL.
     *
     * @return array{?string, ?int}
     */
    public function failureFacts(): array
    {
        return $this->facts;
    }

    /** @param array<mixed> $errorInfo */
    private function capture(array $errorInfo): void
    {
        $state = $errorInfo[0] ?? null;
        $code = $errorInfo[1] ?? null;
        $this->facts = [is_string($state) ? $state : null, is_int($code) ? $code : null];
    }
}
