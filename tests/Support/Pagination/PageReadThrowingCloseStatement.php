<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Support\Pagination;

use PDOStatement;
use RuntimeException;

/** Synthetic seam for the page read cleanup path: fails the close by throwing without releasing the driver result. */
final class PageReadThrowingCloseStatement extends PDOStatement
{
    protected function __construct() {}

    public function closeCursor(): bool
    {
        throw new RuntimeException('synthetic close failure');
    }
}
