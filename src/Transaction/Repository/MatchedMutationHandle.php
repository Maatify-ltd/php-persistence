<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

/**
 * A driver handle whose diagnostics the matched driver may read, held so that library frames carry this holder and
 * never the raw PDO or PDOStatement as an ordinary argument (DEC-041 §5, DEC-048 §3/6). Implemented by exactly
 * {@see MatchedMutationConnectionHandle} and {@see MatchedMutationStatementHandle}.
 *
 * @internal
 */
interface MatchedMutationHandle
{
    /** @return array<array-key, mixed> */
    public function errorInfo(): array;
}
