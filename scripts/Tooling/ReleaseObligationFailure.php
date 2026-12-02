<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tooling;

use RuntimeException;

/** An obligation whose mechanical check failed. The identifier says which one. */
final class ReleaseObligationFailure extends RuntimeException
{
    public function __construct(public readonly string $obligation, string $message)
    {
        parent::__construct($message);
    }
}
