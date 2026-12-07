<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use PDO;
use PDOStatement;
use SensitiveParameter;

/**
 * Holds one driver handle (a connection for its diagnostics, or a statement) so that library frames of the matched
 * driver carry this holder, never the raw PDO or PDOStatement, as an ordinary argument (DEC-041 §5, DEC-048 §3/6).
 * It forwards each call unchanged and adds no behavior, state or policy.
 *
 * @internal
 */
final class MatchedMutationHandle
{
    private function __construct(
        #[SensitiveParameter]
        private readonly PDO|PDOStatement $handle,
    ) {}

    public static function of(#[SensitiveParameter] PDO|PDOStatement $handle): self
    {
        return new self($handle);
    }

    /** @return array<array-key, mixed> */
    public function errorInfo(): array
    {
        return $this->handle->errorInfo();
    }

    public function bindValue(string|int $parameter, mixed $value, int $type): bool
    {
        return $this->statement()->bindValue($parameter, $value, $type);
    }

    public function execute(): bool
    {
        return $this->statement()->execute();
    }

    /** @return list<mixed>|false */
    public function fetchNum(): array|false
    {
        return $this->statement()->fetch(PDO::FETCH_NUM);
    }

    public function errorCode(): ?string
    {
        return $this->statement()->errorCode();
    }

    public function closeCursor(): bool
    {
        return $this->statement()->closeCursor();
    }

    public function rowCount(): int
    {
        return $this->statement()->rowCount();
    }

    private function statement(): PDOStatement
    {
        return $this->handle instanceof PDOStatement ? $this->handle : throw new \LogicException('The handle is not a statement.');
    }
}
