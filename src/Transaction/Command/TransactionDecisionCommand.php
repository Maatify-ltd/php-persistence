<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Command;

/**
 * An explicit decision for the attempt method runWithDecision(), with an
 * independent application payload. The preferred entry point is
 * PdoOneShotTransactionAttempt::runWithDecision(); the deprecated
 * PdoTransactionAttempt::runWithDecision() is retained with the same decision
 * semantics. Payloads, including false, null and objects, pass through
 * unchanged when the attempt confirms the effect. Only runWithDecision()
 * interprets this command; run() returns it as an ordinary result.
 *
 * @template-covariant TPayload
 */
final readonly class TransactionDecisionCommand
{
    /** @param TPayload $payload */
    private function __construct(public bool $isApply, public mixed $payload) {}

    /**
     * Commits the owned transaction, or keeps the work pending in the Host transaction.
     *
     * @template TApplied
     *
     * @param TApplied $payload The payload returned unchanged; null when omitted.
     *
     * @return self<TApplied>
     */
    public static function apply(mixed $payload = null): self
    {
        return new self(true, $payload);
    }

    /**
     * Rolls back the owned transaction, or undoes the work to the Host operation savepoint.
     *
     * @template TDiscarded
     *
     * @param TDiscarded $payload The payload returned unchanged; null when omitted.
     *
     * @return self<TDiscarded>
     */
    public static function discard(mixed $payload = null): self
    {
        return new self(false, $payload);
    }
}
