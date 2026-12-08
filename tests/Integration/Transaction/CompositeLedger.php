<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

/** The test's own statement-ledger reading, shared with the closures of a composite. Test-only. */
final class CompositeLedger
{
    public ?int $questions = null;
}
