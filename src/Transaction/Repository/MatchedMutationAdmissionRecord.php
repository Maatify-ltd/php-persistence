<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Throwable;

/**
 * The exact Throwable one root admission left with, and the driver facts proven for that same failure. Memory only,
 * owned by one root run; it keeps no connection, statement or other state.
 *
 * @internal
 */
final class MatchedMutationAdmissionRecord
{
    private ?Throwable $failure = null;

    /** @var array{?string, ?int} */
    private array $facts = [null, null];

    /** @param array{?string, ?int} $facts */
    public function note(Throwable $failure, array $facts): void
    {
        $this->failure = $failure;
        $this->facts = $facts;
    }

    /** @return array{?string, ?int} Nulls unless this exact failure is the recorded one. */
    public function factsOf(Throwable $failure): array
    {
        return $this->failure === $failure ? $this->facts : [null, null];
    }
}
