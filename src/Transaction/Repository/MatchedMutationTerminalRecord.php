<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Throwable;

/**
 * Authentic terminal record of one bound attempt: the receipt it published and the exact first Throwable of
 * the operation, if any, with the one evidence view of that exact Throwable. Created only by the attempt's own terminal handoff, in one memory-only
 * finalization with the transition of its lease, and visible before the result returns or the failure escapes. It
 * holds no connection, owner or attempt, but its first Throwable may reference objects through its own trace.
 *
 * @internal
 */
final readonly class MatchedMutationTerminalRecord
{
    public function __construct(
        public MatchedMutationSettlementDTO $settlement,
        public ?Throwable $first,
        public ?MatchedMutationFailureEvidenceDTO $evidence = null,
    ) {}
}
