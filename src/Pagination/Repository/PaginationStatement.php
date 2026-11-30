<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Repository;

use PDOStatement;

/**
 * @internal Holds one pagination statement so library helper frames carry this
 * holder, not the driver statement, as an ordinary argument.
 */
final class PaginationStatement
{
    public function __construct(private readonly PDOStatement $statement) {}

    public function bindValue(string $parameter, string|int|bool|null $value, int $type): bool
    {
        return $this->statement->bindValue($parameter, $value, $type);
    }

    public function execute(): bool
    {
        return $this->statement->execute();
    }

    public function columnCount(): int
    {
        return $this->statement->columnCount();
    }

    public function fetch(int $mode): mixed
    {
        return $this->statement->fetch($mode);
    }

    /** @return array<mixed> */
    public function fetchAll(int $mode): array
    {
        return $this->statement->fetchAll($mode);
    }

    public function errorCode(): ?string
    {
        return $this->statement->errorCode();
    }

    public function closeCursor(): bool
    {
        return $this->statement->closeCursor();
    }
}
