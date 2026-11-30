<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Support\Pagination;

use PDOStatement;

/** Synthetic seam for the page read cleanup path: reports a failed close without releasing the driver result. */
final class PageReadFalseCloseStatement extends PDOStatement
{
    protected function __construct() {}

    public function closeCursor(): bool
    {
        return false;
    }
}
