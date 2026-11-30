<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Repository;

use PDOStatement;

/**
 * @internal Holds one pagination statement so library helper frames carry this
 * holder, not the driver statement, as an ordinary argument. A call that
 * reports failure by return value records this statement's own errorInfo().
 */
final class PaginationStatement
{
    private readonly PaginationDriverFacts $facts;

    public function __construct(private readonly PDOStatement $statement, ?PaginationDriverFacts $facts = null)
    {
        $this->facts = $facts ?? new PaginationDriverFacts();
    }

    public function bindValue(string $parameter, string|int|bool|null $value, int $type): bool
    {
        $this->facts->clear();

        return $this->checked($this->statement->bindValue($parameter, $value, $type));
    }

    public function execute(): bool
    {
        $this->facts->clear();

        return $this->checked($this->statement->execute());
    }

    public function columnCount(): int
    {
        $this->facts->clear();

        return $this->statement->columnCount();
    }

    public function fetch(int $mode): mixed
    {
        $this->facts->clear();
        $row = $this->statement->fetch($mode);
        if ($row === false && $this->facts->enabled()) {
            // End of rows records a success state, which is never reported as a failure fact.
            $this->facts->capture($this->statement->errorInfo());
        }

        return $row;
    }

    /** @return array<mixed> */
    public function fetchAll(int $mode): array
    {
        $this->facts->clear();

        return $this->statement->fetchAll($mode);
    }

    public function errorCode(): ?string
    {
        return $this->statement->errorCode();
    }

    public function closeCursor(): bool
    {
        $this->facts->clear();

        return $this->checked($this->statement->closeCursor());
    }

    private function checked(bool $result): bool
    {
        if (! $result && $this->facts->enabled()) {
            $this->facts->capture($this->statement->errorInfo());
        }

        return $result;
    }
}
