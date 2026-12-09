<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;

/** The test's own statement-ledger reading, shared with the closures of a composite. Test-only. */
final class CompositeLedger
{
    public ?int $questions = null;

    /** A child's receipt as it returned, before its root decided. */
    public ?MatchedMutationSettlementDTO $childReceipt = null;
}
