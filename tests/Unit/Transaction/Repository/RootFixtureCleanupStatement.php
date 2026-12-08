<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use PDOStatement;

/** Single-value statement of the scripted cleanup observer. */
final class RootFixtureCleanupStatement extends PDOStatement
{
    public function __construct(private readonly ?string $value) {}

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->value ?? false;
    }
}
