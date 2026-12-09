<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Closure;
use RuntimeException;

/**
 * Test-only: a genuine external Throwable whose destruction runs Host code. The destruction is logged, then the
 * optional Host hook runs (it may reenter the owner or throw), so a test can see exactly when the library lets go of its
 * last strong reference.
 */
final class DestructionProbe extends RuntimeException
{
    public function __construct(string $message, private readonly CompositeCallCounter $log, private readonly ?Closure $onDestroy = null)
    {
        parent::__construct($message);
    }

    public function __destruct()
    {
        $this->log->events[] = 'destroyed:' . $this->getMessage();
        if ($this->onDestroy !== null) {
            ($this->onDestroy)();
        }
    }
}
