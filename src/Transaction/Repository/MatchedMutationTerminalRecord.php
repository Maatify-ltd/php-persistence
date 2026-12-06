<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Throwable;

/**
 * Authentic terminal record of one bound attempt: the receipt it published and the exact first Throwable of
 * the operation, if any. Created only by the attempt's own terminal handoff, before the lease is settled
 * and before the result or the failure leaves the attempt. It holds no connection, owner or attempt.
 *
 * @internal
 */
final readonly class MatchedMutationTerminalRecord
{
    public function __construct(
        public MatchedMutationSettlementDTO $settlement,
        public ?Throwable $first,
    ) {}
}
