<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
use Throwable;
use WeakReference;

/**
 * Per-operation record of where the first Throwable of one bound attempt was proven to occur. It exists only on
 * the bound path: the engine and the driver receive it explicitly and an unbound call has none. It is not a
 * registry, holds no connection, owner or statement, and is owned by exactly one attempt.
 *
 * The first recorded Throwable wins and is never replaced, so a later successful or failed call, a cleanup
 * failure or a repeat cannot overwrite it. Evidence is disclosed only for the exact object that was recorded.
 *
 * @internal
 */
final class MatchedMutationFailureRecorder
{
    /** @var WeakReference<Throwable>|null Weak: the attempt's terminal record holds the Throwable, this record must never keep it or its trace alive. */
    private ?WeakReference $failure = null;
    private Source $source = Source::Unattributed;
    private ?Site $site = null;
    private ?int $preCallErrorMode = null;
    private ?string $sqlState = null;
    private ?int $driverCode = null;
    private bool $duplicate = false;

    /**
     * @param ?int $preCallErrorMode Only an error mode actually read immediately before the intended execute.
     * @param ?string $sqlState Verified together with the code, never guessed.
     */
    public function record(
        Throwable $failure,
        Source $source,
        Site $site,
        ?int $preCallErrorMode = null,
        ?string $sqlState = null,
        ?int $driverCode = null,
        bool $duplicate = false,
    ): void {
        if ($this->failure !== null) {
            return;
        }
        $this->failure = WeakReference::create($failure);
        $this->source = $source;
        $this->site = $site;
        $this->preCallErrorMode = $preCallErrorMode;
        $this->sqlState = $sqlState !== null && $driverCode !== null ? $sqlState : null;
        $this->driverCode = $sqlState !== null && $driverCode !== null ? $driverCode : null;
        $this->duplicate = $duplicate;
    }

    /** How the first recorded Throwable arose, only when this exact object is the recorded one. */
    public function sourceOf(Throwable $failure): ?Source
    {
        return $this->failure?->get() === $failure ? $this->source : null;
    }

    /**
     * The proven SQLSTATE and driver code of exactly this Throwable, or nulls. Nothing is borrowed from another
     * operation or from the Throwable's own fields.
     *
     * @return array{?string, ?int}
     */
    public function factsOf(Throwable $failure): array
    {
        return $this->failure?->get() === $failure ? [$this->sqlState, $this->driverCode] : [null, null];
    }

    /**
     * The evidence for exactly this Throwable. When the recorded object is another one, or nothing was recorded,
     * the origin is unproven and no other operation's fact is used.
     */
    public function evidenceFor(Throwable $first, MatchedMutationSettlementDTO $settlement): MatchedMutationFailureEvidenceDTO
    {
        if ($this->failure?->get() !== $first) {
            return new MatchedMutationFailureEvidenceDTO(Source::Unattributed, null, null, null, null, false, $settlement);
        }

        return new MatchedMutationFailureEvidenceDTO(
            $this->source,
            $this->site,
            $this->preCallErrorMode,
            $this->sqlState,
            $this->driverCode,
            $this->duplicate,
            $settlement,
        );
    }
}
