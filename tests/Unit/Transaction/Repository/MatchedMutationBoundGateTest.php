<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Closure;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException as Failure;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationExecution as Execution;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationTarget as Target;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The bound attempt's authority gate at the driver seam, with a scripted driver: a rejection stops the very next
 * interaction, never claims a dispatch that was not sent, and no driver call follows it.
 */
final class MatchedMutationBoundGateTest extends TestCase
{
    private const ROW = [42, 'ABC-001', "\0\xff\x01"];

    /**
     * @param Closure(MatchedMutationScriptedPdo): bool $reject Answers true from the call that must be refused on.
     *
     * @return array{MatchedMutationScriptedPdo, Execution, ?Throwable, int, int}
     */
    private static function scenario(Closure $reject): array
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [self::ROW];
        $rejectedAt = -1;
        $reads = -1;
        $attributes = -1;
        $rowCounts = -1;
        $gate = static function () use ($pdo, $reject, &$rejectedAt, &$reads, &$attributes, &$rowCounts): bool {
            if ($rejectedAt >= 0 || $reject($pdo)) {
                if ($rejectedAt < 0) {
                    $rejectedAt = count($pdo->trace);
                    $reads = $pdo->diagnosticReads;
                    $attributes = $pdo->attributeReads;
                    $rowCounts = $pdo->rowCountReads;
                }

                return false;
            }

            return true;
        };
        $execution = new Execution($pdo, $gate);
        $plan = new Plan('fixture', 'rules', [
            'tenant_id' => Domain::integer(0, '18446744073709551615'),
            'code' => Domain::text(),
            'token' => Domain::binary(),
        ], ['effect']);
        $failure = null;

        try {
            $execution->runTarget(
                Target::identity($plan, $plan->normalizeIdentity(['tenant_id' => 42, 'code' => 'ABC-001', 'token' => "\0\xff\x01"])),
                ['effect' => 'deny'],
                Ownership::Owned,
            );
        } catch (Throwable $caught) {
            $failure = $caught;
        }
        self::assertGreaterThanOrEqual(0, $rejectedAt, 'The scripted rejection point was reached.');
        self::assertSame($rejectedAt, count($pdo->trace), 'No driver call follows the rejection.');
        self::assertSame($reads, $pdo->diagnosticReads, 'No diagnostic read follows the rejection.');
        self::assertSame($attributes, $pdo->attributeReads, 'No attribute read follows the rejection.');
        self::assertSame($rowCounts, $pdo->rowCountReads, 'No rowCount read follows the rejection.');

        return [$pdo, $execution, $failure, $rejectedAt, $reads];
    }

    private static function occurrences(MatchedMutationScriptedPdo $pdo, string $call): int
    {
        return count(array_filter($pdo->calls, static fn(string $name): bool => $name === $call));
    }

    public function testRejectionBeforeTheEofDiagnosticReadsNoErrorCode(): void
    {
        [$pdo, $execution, $failure, , $reads] = self::scenario(static fn(MatchedMutationScriptedPdo $pdo): bool => self::occurrences($pdo, 'fetch:read') >= 2);

        self::assertInstanceOf(Failure::class, $failure);
        self::assertSame(Stage::Read, $failure->failureStage);
        self::assertSame(0, $pdo->readErrorCodeChecks, 'errorCode was not reached after the rejected authority.');
        self::assertGreaterThanOrEqual(0, $reads);
        self::assertNotNull($execution->settlement());
    }

    public function testRejectionBeforeTheUpdateIsSentNeverClaimsADispatch(): void
    {
        // The gate refuses once every parameter is bound and before the marker: nothing was sent.
        [$pdo, $execution, $failure] = self::scenario(static fn(MatchedMutationScriptedPdo $pdo): bool => self::occurrences($pdo, 'bind:update') >= 4 && self::occurrences($pdo, 'execute:update') === 0);

        self::assertInstanceOf(Failure::class, $failure);
        self::assertSame(0, self::occurrences($pdo, 'execute:update'), 'The UPDATE was never executed.');
        $settlement = $execution->settlement();
        self::assertNotNull($settlement, 'A receipt was published.');
        self::assertSame(Effect::NoWrite, $settlement->operationOutcome, 'No possible dispatch was recorded.');
    }

    public function testRejectionAfterTheUpdateWasSentIsStillRecordedAsPossibleDispatch(): void
    {
        [$pdo, $execution, $failure] = self::scenario(static fn(MatchedMutationScriptedPdo $pdo): bool => self::occurrences($pdo, 'execute:update') >= 1);

        self::assertInstanceOf(Failure::class, $failure);
        self::assertSame(1, self::occurrences($pdo, 'execute:update'));
        self::assertSame(Effect::Unknown, $execution->settlement()?->operationOutcome);
        self::assertSame(0, $pdo->rowCountReads, 'rowCount is not read once the authority was refused right after execute.');
    }
}
