<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Closure;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Throwable;

/**
 * Internal opt-in seam through which one bound root transaction drives the existing
 * {@see TransactionAttemptExecution} verified Owned lifecycle. It is not a second state machine: it only supplies
 * the root-specific admission, the callback phase of the single claim registry, the memory-only gate answer and the
 * authentic terminal handoff. Every closure is memory only except admission, which uses the shared matched driver.
 *
 * @internal
 */
final readonly class MatchedMutationRootSeam
{
    /**
     * @param Closure(): ?string $admit Session id once the connection is proven idle and eligible; null for a known,
     *     side-effect free refusal. A probe failure throws.
     * @param Closure(): bool $enterCallback Opens the callback phase of this root lease.
     * @param Closure(): void $leaveCallback Ends the callback phase of this root lease.
     * @param Closure(): bool $gate Memory-only: this root lease is current, nothing is stopped or pending, and the
     *     root is not inside its callback.
     * @param Closure(): ?Throwable $stopCause The exact recorded cause of a stop, if still alive.
     * @param Closure(bool): bool $handOff Settles exactly this root's own lease; true only for an authentic handoff.
     * @param Closure(?Throwable): void $publish Publishes the exact first Throwable of this root.
     * @param (Closure(Throwable): array{?string, ?int})|null $admissionFacts Proven driver facts of exactly this
     *     admission failure, captured at the failing admission call under current authority; nulls when unproven.
     *     Null keeps the holder's own facts.
     * @param (Closure(TransactionAttemptSettlementDTO, ?Throwable): void)|null $record Receives the root's actual
     *     pre-handback terminal proof, memory only, strictly before the lease is handed back. Without it the owner
     *     has no proof and its handback must be refused. Never public.
     */
    public function __construct(
        public Closure $admit,
        public Closure $enterCallback,
        public Closure $leaveCallback,
        public Closure $gate,
        public Closure $stopCause,
        public Closure $handOff,
        public Closure $publish,
        public ?Closure $admissionFacts = null,
        public ?Closure $record = null,
    ) {}
}
