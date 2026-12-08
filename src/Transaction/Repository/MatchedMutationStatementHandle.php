<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use PDO;
use PDOStatement;
use SensitiveParameter;

/**
 * Holds one statement so that library frames carry this holder, never the raw PDOStatement. It forwards each call
 * unchanged and adds no behavior, state or policy; a bound value stays protected in this frame too.
 *
 * @internal
 */
final class MatchedMutationStatementHandle implements MatchedMutationHandle
{
    public function __construct(
        #[SensitiveParameter]
        private readonly PDOStatement $statement,
    ) {}

    /** @return array<array-key, mixed> */
    public function errorInfo(): array
    {
        return $this->statement->errorInfo();
    }

    public function bindValue(string|int $parameter, #[SensitiveParameter] mixed $value, int $type): bool
    {
        return $this->statement->bindValue($parameter, $value, $type);
    }

    public function execute(): bool
    {
        return $this->statement->execute();
    }

    /** @return list<mixed>|false */
    public function fetchNum(): array|false
    {
        return $this->statement->fetch(PDO::FETCH_NUM);
    }

    public function errorCode(): ?string
    {
        return $this->statement->errorCode();
    }

    public function closeCursor(): bool
    {
        return $this->statement->closeCursor();
    }

    public function rowCount(): int
    {
        return $this->statement->rowCount();
    }
}
