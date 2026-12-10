<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use PDOException;
use RuntimeException;

/**
 * A Host-raised PDOException subclass whose diagnostic property is unset behind accessors that throw.
 * Every accessor invocation is counted, so a test can prove whether Host code was reached.
 */
final class HostRaisedPdoException extends PDOException
{
    /** Number of times a diagnostic accessor ran. */
    public int $accessorReads = 0;

    public function __construct(string $message)
    {
        parent::__construct($message);
        $property = 'errorInfo'; // The declared diagnostic property is removed, so every read reaches the accessors.
        unset($this->{$property});
    }

    public function __isset(string $name): bool
    {
        ++$this->accessorReads;
        throw new RuntimeException('secondary diagnostic failure');
    }

    public function __get(string $name): never
    {
        ++$this->accessorReads;
        throw new RuntimeException('secondary diagnostic failure');
    }
}
