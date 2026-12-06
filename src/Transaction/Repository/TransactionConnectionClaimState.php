<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use WeakReference;

/**
 * Per-connection authority record kept by {@see TransactionConnectionClaim}. Registration, the active
 * lease and sticky retirement are separate facts. It holds no strong reference to the connection, the
 * owner registration or any attempt.
 *
 * @internal
 */
final class TransactionConnectionClaimState
{
    /** An opaque Protected, Verified or unbound matched claim, exactly the published meaning. */
    public bool $legacy = false;

    /** @var WeakReference<MatchedMutationOwnerRegistration>|null */
    public ?WeakReference $registration = null;

    public ?TransactionConnectionLease $lease = null;

    /** Sticky while the connection object lives. */
    public bool $retired = false;

    /** Whether any claim, active lease or retirement forbids a new participant. Registration alone never does. */
    public function blocks(): bool
    {
        return $this->legacy || $this->lease !== null || $this->retired;
    }

    public function liveRegistration(): ?MatchedMutationOwnerRegistration
    {
        return $this->registration?->get();
    }

    public function isEmpty(): bool
    {
        return ! $this->blocks() && $this->liveRegistration() === null;
    }
}
