<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Support\Pagination;

use PDOStatement;

/** Synthetic statement whose failed close reports its own errorInfo, distinct from its connection's. */
final class PageReadFactsStatement extends PDOStatement
{
    protected function __construct() {}

    public function closeCursor(): bool
    {
        return false;
    }

    public function columnCount(): int
    {
        return 1;
    }

    /** @return array{string, int, string} */
    public function errorInfo(): array
    {
        return ['HY000', 2014, 'statement diagnostic'];
    }
}
