<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\DTO;

use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum;

/**
 * Immutable, data-only evidence about the first Throwable of one finished bound matched mutation. Added in 1.2.0,
 * absent from 1.1.0. Obtain it only from `PdoMatchedMutationOwner::failureOf()`.
 *
 * It is evidence, never authority: it grants no retry, reuse, recovery or cleanup right and the connection
 * keeps the disposition of the settlement. The fields are verified facts about this one failure, separate from
 * the coarse diagnostic fields of the settlement. It carries no Throwable, trace, PDO, statement, SQL,
 * binding, errorInfo or driver text. It adds no custom serialization or JSON contract; it is not `JsonSerializable`.
 */
final readonly class MatchedMutationFailureEvidenceDTO
{
    /**
     * @param MatchedMutationFailureSourceEnum $source Where the Throwable was proven to originate.
     * @param ?MatchedMutationFailureSiteEnum $site The exact call or check boundary, or null when unproven.
     * @param ?int $preCallErrorMode The PDO::ATTR_ERRMODE actually read immediately before the intended target UPDATE execute, only for a failure of that execute; otherwise null. A value that is not ERRMODE_SILENT, ERRMODE_WARNING or ERRMODE_EXCEPTION is published as null. Never a catch-time value.
     * @param ?string $sqlState SQLSTATE verified from the emitting statement or handle for this failure, or null.
     * @param ?int $driverCode Driver code verified together with the SQLSTATE, or null.
     * @param bool $verifiedTargetExecuteDuplicate True only for the exact E1 predicate: the intended UPDATE execute failed with a verified duplicate-key conflict (SQLSTATE 23000, driver code 1062) under the library's own proof.
     * @param MatchedMutationSettlementDTO $settlement The same terminal receipt the attempt published.
     */
    public function __construct(
        public MatchedMutationFailureSourceEnum $source,
        public ?MatchedMutationFailureSiteEnum $site,
        public ?int $preCallErrorMode,
        public ?string $sqlState,
        public ?int $driverCode,
        public bool $verifiedTargetExecuteDuplicate,
        public MatchedMutationSettlementDTO $settlement,
    ) {}
}
