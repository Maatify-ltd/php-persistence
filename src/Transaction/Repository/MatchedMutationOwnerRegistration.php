<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use PDO;
use SensitiveParameter;
use WeakReference;

/**
 * The logical identity of one registered {@see PdoMatchedMutationOwner}. Registration is memory only: it is
 * not an active delegation, performs no SQL and grants no authority by itself. It refers to the connection
 * weakly and holds no attempt, failure or receipt: each attempt keeps its own terminal record.
 *
 * Only {@see TransactionConnectionClaim::register()} makes an instance live. An instance created elsewhere
 * is never accepted as an owner, so a consumer cannot mint authority by constructing one.
 *
 * @internal
 */
final class MatchedMutationOwnerRegistration
{
    /** @var WeakReference<PDO> */
    private readonly WeakReference $connection;

    public function __construct(#[SensitiveParameter] PDO $pdo, public readonly bool $guardedNonStrict)
    {
        $this->connection = WeakReference::create($pdo);
    }

    private bool $authorityLost = false;

    public function connection(): ?PDO
    {
        return $this->connection->get();
    }

    /** Records, in memory, that an operation of this owner lost its authority without an authentic handoff. */
    public function markAuthorityLost(): void
    {
        $this->authorityLost = true;
    }

    public function hasLostAuthority(): bool
    {
        return $this->authorityLost;
    }
}
