<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use PDOStatement;
use RuntimeException;

/** Single-value statement of the scripted cleanup observer. */
final class RootFixtureCleanupStatement extends PDOStatement
{
    public function __construct(
        private readonly RootFixtureCleanupObserver $observer,
        private readonly mixed $value,
        private readonly bool|RuntimeException $close,
    ) {}

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->value;
    }

    public function closeCursor(): bool
    {
        $this->observer->trace[] = 'close';
        if ($this->close instanceof RuntimeException) {
            throw $this->close;
        }

        return $this->close;
    }
}
