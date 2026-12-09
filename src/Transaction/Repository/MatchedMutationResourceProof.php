<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Closure;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use Throwable;

/**
 * The one shared, memory-gated resource proof of the owner compositions, on the shared matched driver: the qualified
 * idle admission of a bound root and of a Basic resource scope, and the same-session continuity proof of a scope
 * handback or a hostWork boundary. Every driver interaction is preceded by the caller's memory-only gate. It changes
 * no Host attribute or session setting and sends no transaction control.
 *
 * @internal
 * @phpstan-import-type Session from MatchedMutationDriver
 */
final class MatchedMutationResourceProof
{
    private function __construct() {}

    /**
     * Memory-gated qualified admission. Returns the verified session snapshot of a proven idle, eligible connection,
     * or null for a known refusal; a probe that cannot be proven throws.
     *
     * A failure the library itself detected or reported by return value while proving admission leaves as a
     * {@see TransactionExecutionException} with the given message, with the facts proven at that exact call under current
     * authority. A Throwable of an external call, or any other Throwable, leaves as the exact object, never relabelled.
     *
     * @param bool $exactClass Whether the connection is exactly PDO or Pdo\Mysql.
     * @param Closure(int): mixed $read The gated attribute read of the eligibility predicate.
     * @param Closure(): mixed $mode Reads the error mode, a driver call made only after the gate answered.
     * @param Closure(): bool $gate
     * @param MatchedMutationAdmissionRecord $admission Receives the exact failure and its proven facts.
     *
     * @return Session|null
     */
    public static function admit(
        bool $exactClass,
        Closure $read,
        Closure $mode,
        MatchedMutationDriver $driver,
        Closure $gate,
        bool $guarded,
        MatchedMutationFailureRecorder $recorder,
        MatchedMutationAdmissionRecord $admission,
        string $unconfirmed,
    ): ?array {
        try {
            return self::qualify($exactClass, $read, $mode, $driver, $gate, $guarded, $recorder);
        } catch (Throwable $failure) {
            $source = $recorder->sourceOf($failure);
            $out = $source === Source::LibraryDetected || $source === Source::DriverReturnedFailure
                ? new TransactionExecutionException($unconfirmed, previous: $failure)
                : $failure;
            $admission->note($out, $recorder->factsOf($failure));

            throw $out;
        }
    }

    /**
     * Same-session continuity of an owning frame at a boundary: the activity before and after a fresh probe, and the
     * probed session and its settings, equal the verified snapshot and the expected state (idle for a Basic scope,
     * active inside a root). Throws the exact Throwable of a failing call, or a library-detected
     * {@see TransactionExecutionException} when the proof does not hold. The gate is checked before the first driver
     * call and again after the last driver result, so an authority lost during the final read never yields a normal
     * return. Never retries and never recovers.
     *
     * @param Session $expected
     * @param Closure(): bool $gate
     */
    public static function requireContinuity(MatchedMutationDriver $driver, Closure $gate, array $expected, bool $active, bool $guarded): void
    {
        if (! self::open($gate)) {
            throw new TransactionExecutionException('The resource scope authority is no longer current.');
        }
        $prior = $driver->activityHint();
        [$session, $observed] = $driver->inspect(Stage::Probe, $guarded);
        if (! self::open($gate)) {
            throw new TransactionExecutionException('The resource scope authority was lost during its boundary proof.');
        }
        if ($prior !== $active || $observed !== $active || $session !== $expected) {
            throw new TransactionExecutionException('The resource scope could not confirm the same session in its expected state.');
        }
    }

    /**
     * Asks the memory-only gate now. Each call is a fresh answer: the authority can change between two driver calls.
     *
     * @param Closure(): bool $gate
     *
     * @phpstan-impure
     */
    private static function open(Closure $gate): bool
    {
        return $gate();
    }

    /**
     * @param Closure(int): mixed $read
     * @param Closure(): mixed $mode
     * @param Closure(): bool $gate
     *
     * @return Session|null
     */
    private static function qualify(bool $exactClass, Closure $read, Closure $mode, MatchedMutationDriver $driver, Closure $gate, bool $guarded, MatchedMutationFailureRecorder $recorder): ?array
    {
        if (! MatchedMutationDriver::eligibleThrough($exactClass, $read)) {
            return null;
        }
        if (! $gate()) {
            throw new TransactionExecutionException('The bound transaction authority is no longer current.');
        }
        if (! in_array($mode(), [PDO::ERRMODE_SILENT, PDO::ERRMODE_WARNING, PDO::ERRMODE_EXCEPTION], true)) {
            return null;
        }
        $prior = $driver->activityHint();
        [$session, $active] = $driver->inspect(Stage::Probe, $guarded);
        if ($prior !== $active) {
            $drift = new MatchedMutationExecutionException('The transaction state changed while the bound transaction was admitted.', Stage::Probe);
            $recorder->record($drift, Source::LibraryDetected, Site::AdmissionEligibility);

            throw $drift;
        }
        $modes = explode(',', $session['sqlMode']);
        $strict = in_array('STRICT_TRANS_TABLES', $modes, true) || in_array('STRICT_ALL_TABLES', $modes, true);
        if ($active
            || $session['autocommit'] !== 1
            || ! in_array($session['isolation'], ['READ-COMMITTED', 'REPEATABLE-READ'], true)
            || (! $strict && ! $guarded)
            || $session['readOnly'] !== 0
            || $session['foreignKeys'] !== 1
            || $session['uniqueChecks'] !== 1
        ) {
            return null;
        }

        return $session;
    }
}
