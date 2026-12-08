<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

/** Typed mutable state shared between a test and the closures it hands to the root seam. Test-only. */
final class RootGateState
{
    public bool $closed = false;

    /** @var list<mixed>|null Every driver and diagnostic ledger, taken at the actual closure boundary. */
    public ?array $snapshot = null;

    /** @return list<mixed> */
    public static function ledger(MatchedMutationScriptedPdo $pdo): array
    {
        return [
            $pdo->calls,
            $pdo->trace,
            $pdo->controlSql,
            $pdo->controls,
            $pdo->workloadSql,
            $pdo->diagnosticReads,
            $pdo->errorCodeLog,
            $pdo->readErrorCodeChecks,
            $pdo->attributeReads,
            $pdo->attributeLog,
            $pdo->rowCountReads,
        ];
    }
}
