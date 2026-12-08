<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use PDO;

/** Connection the parent fixture cleanup inspects: the number of checks proves the parent tearDown ran. */
final class RootFixtureConnectionProbe extends PDO
{
    public int $checks = 0;

    public function __construct() {}

    public function inTransaction(): bool
    {
        ++$this->checks;

        return false;
    }
}
