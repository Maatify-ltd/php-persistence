<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Support\Transaction;

use PDO;
use PDOStatement;

/** Synthetic statement: rows are read, then the release fails with its own errorInfo. */
final class TransactionAttemptFalseCloseStatement extends PDOStatement
{
    protected function __construct() {}

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return [[1]];
    }

    public function closeCursor(): bool
    {
        return false;
    }

    /** @return array{string, int, string} */
    public function errorInfo(): array
    {
        return ['HY000', 2014, 'statement diagnostic'];
    }
}
