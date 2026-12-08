<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use PDO;
use SensitiveParameter;

/**
 * Holds the connection for its diagnostics only. It forwards the call unchanged and adds no behavior or state.
 *
 * @internal
 */
final class MatchedMutationConnectionHandle implements MatchedMutationHandle
{
    public function __construct(
        #[SensitiveParameter]
        private readonly PDO $pdo,
    ) {}

    /** @return array<array-key, mixed> */
    public function errorInfo(): array
    {
        return $this->pdo->errorInfo();
    }
}
