<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use LogicException;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException as Failure;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationExecution as Execution;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationTarget as Target;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Throwable;

/** Fault-injected driver boundary; real PDO eligibility and attribution are covered by Integration. */
final class GuardedNonStrictMatchedMutationTest extends TestCase
{
    public function testFactoryIsAnIndependentAdditiveOneShotSelection(): void
    {
        $factory = (new ReflectionClass(Attempt::class))->getMethod('withGuardedNonStrict');
        self::assertTrue($factory->isStatic() && $factory->isPublic());
        self::assertSame([], $factory->getParameters());
        self::assertContains((string) $factory->getReturnType(), ['self', Attempt::class]);
        self::assertNull((new ReflectionClass(Attempt::class))->getConstructor());
        $first = Attempt::withGuardedNonStrict();
        $second = Attempt::withGuardedNonStrict();
        self::assertNotSame($first, $second);
        self::assertNull($first->settlement());
        self::assertNull($second->settlement());
    }

    private static function target(): Target
    {
        $plan = new Plan('fixture', 'rules', ['id' => Domain::integer(0, 999)], ['v']);

        return Target::identity($plan, $plan->normalizeIdentity(7));
    }

    private static function executeGuarded(Execution $execution): bool
    {
        return $execution->runTarget(self::target(), ['v' => 'sensitive-value'], null, true);
    }

    public function testGuardIsPrecreatedAndReadsOnlyAfterTheWorkloadCursorIsClosed(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->sqlMode = '';
        $execution = new Execution($pdo);
        self::assertTrue(self::executeGuarded($execution));
        self::assertSame(Disposition::IdleConfirmed, $execution->settlement()?->disposition);
        self::assertLessThan(array_search('prepare:update', $pdo->calls, true), array_search('prepare:warnings', $pdo->calls, true));
        $start = array_search('execute:update', $pdo->calls, true);
        self::assertIsInt($start);
        self::assertSame(['execute:update', 'close:update', 'execute:warnings', 'fetch:warnings', 'fetch:warnings', 'close:warnings'], array_slice($pdo->calls, $start, 6));
    }

    /** @return iterable<string, array{list<list<mixed>>}> */
    public static function rejectedCounts(): iterable
    {
        foreach ([[], [[-1]], [['-1']], [[0.0]], [[false]], [[null]], [['00']], [['0.0']], [[' 0']], [[0, 0]], [[0], [0]], [[1]], [['18446744073709551615']]] as $i => $rows) {
            yield (string) $i => [$rows];
        }
    }

    /** @param list<list<mixed>> $rows */
    #[DataProvider('rejectedCounts')]
    public function testNoAmbiguousOrNonzeroCountCanCommitOrLookLikeAbsence(array $rows): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->sqlMode = '';
        $pdo->warningRows = $rows;
        $execution = new Execution($pdo);
        try {
            self::executeGuarded($execution);
            self::fail('Expected diagnostic failure.');
        } catch (Failure $failure) {
            self::assertSame(Stage::Update, $failure->failureStage);
            self::assertNull($failure->sqlState);
            self::assertNull($failure->driverCode);
            self::assertStringNotContainsString('sensitive-value', $failure->getMessage());
        }
        self::assertSame(['begin', 'rollback'], $pdo->controls);
        self::assertSame(Effect::RolledBack, $execution->settlement()?->operationOutcome);
    }

    public function testStrictAndMissingPathsHaveNoDiagnosticSql(): void
    {
        foreach ([true, false] as $strict) {
            $pdo = new MatchedMutationScriptedPdo();
            if (!$strict) {
                $pdo->sqlMode = '';
                $pdo->rows = [];
            }
            self::assertSame($strict, self::executeGuarded(new Execution($pdo)));
            self::assertNotContains('prepare:warnings', $pdo->calls);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function faults(): iterable
    {
        foreach (['prepare:warnings', 'execute:warnings', 'fetch:warnings:1', 'fetch:warnings:2', 'close:warnings', 'close:update'] as $point) {
            yield $point => [$point];
        }
    }

    #[DataProvider('faults')]
    public function testTheOriginalFaultWinsAndUnconfirmedCursorRetiresWithoutCleanup(string $point): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->sqlMode = '';
        $original = new RuntimeException('first');
        $pdo->faults[$point] = $original;
        if ($point !== 'close:warnings') {
            $pdo->faults['close:warnings'] = new LogicException('secondary');
        }
        $execution = new Execution($pdo);
        try {
            self::executeGuarded($execution);
            self::fail('Expected fault.');
        } catch (Throwable $failure) {
            self::assertSame($original, $failure);
        }
        self::assertNotContains('commit', $pdo->controls);
        if ($point === 'close:warnings' || $point === 'close:update') {
            self::assertSame(Disposition::DiscardRequired, $execution->settlement()?->disposition);
            self::assertSame(['begin'], $pdo->controls);
        }
    }
    #[DataProvider('faults')]
    public function testFalseDriverReturnsKeepActualEvidenceAndNeverCommit(string $point): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->sqlMode = '';
        $pdo->faults[$point] = false;
        $execution = new Execution($pdo);
        try {
            self::executeGuarded($execution);
            self::fail('Unacknowledged diagnostics cannot commit.');
        } catch (Failure $failure) {
            self::assertSame(Stage::Update, $failure->failureStage);
            self::assertSame($point === 'prepare:warnings' ? 2013 : 1062, $failure->driverCode);
        }
        self::assertNotContains('commit', $pdo->controls);
        if (str_starts_with($point, 'close:') || $point === 'prepare:warnings') {
            self::assertSame(Disposition::DiscardRequired, $execution->settlement()?->disposition);
            self::assertSame(['begin'], $pdo->controls);
        } else {
            self::assertSame(Effect::RolledBack, $execution->settlement()?->operationOutcome);
        }
    }

    public function testCanonicalTextZeroIsAcceptedWithoutNumericCoercion(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->sqlMode = '';
        $pdo->warningRows = [['0']];
        self::assertTrue(self::executeGuarded(new Execution($pdo)));
    }

}
