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
        self::assertSame(0, (new ReflectionClass(Attempt::class))->getConstructor()?->getNumberOfParameters(), 'The no-op constructor only carries the DEP-002 marker and takes nothing.');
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

    /** @return iterable<string, array{bool, int, list<int|null>, bool}> */
    public static function unverifiedNullModes(): iterable
    {
        yield 'no opt-in' => [false, \PDO::NULL_EMPTY_STRING, [1, 0], false];
        yield 'no fetch conversion' => [true, \PDO::NULL_NATURAL, [1, 0], false];
        yield 'null mode witness' => [true, \PDO::NULL_EMPTY_STRING, [0, null], true];
        yield 'nonempty mode witness' => [true, \PDO::NULL_EMPTY_STRING, [1, 3], true];
    }

    /** @param list<int|null> $witness */
    #[DataProvider('unverifiedNullModes')]
    public function testUnexpectedNullSqlModeIsNotAssumedEmptyOutsideTheEstablishedConversion(bool $allowed, int $oracleNulls, array $witness, bool $expectedWitnessQuery): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->oracleNulls = $oracleNulls;
        $pdo->sessionValues['probe:1'] = [14, 1, '8.4.13', null, 1, 1];
        $pdo->sessionValues['empty-mode:1'] = $witness;
        try {
            (new \Maatify\PhpPersistence\Transaction\Repository\MatchedMutationDriver($pdo))->inspect(Stage::Probe, $allowed);
            self::fail('An unverified null SQL mode must fail.');
        } catch (Failure $failure) {
            self::assertSame(Stage::Probe, $failure->failureStage);
        }
        self::assertSame([], $pdo->controls);
        self::assertSame($expectedWitnessQuery, in_array('query:empty-mode', $pdo->calls, true));
    }

    public function testEachConfirmationStillVerifiesTheEmptyModeAndRejectsSessionDrift(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->oracleNulls = \PDO::NULL_EMPTY_STRING;
        for ($probe = 1; $probe <= 8; ++$probe) {
            $pdo->sessionValues["probe:$probe"] = [14, 1, '8.4.13', null, 1, 1];
        }
        $pdo->sessionValues['empty-mode:2'] = [1, 3];
        $execution = new Execution($pdo);
        try {
            self::executeGuarded($execution);
            self::fail('Changed mode cannot pass confirmation.');
        } catch (Failure) {
            self::assertNotContains('execute:update', $pdo->calls);
            self::assertSame(Disposition::DiscardRequired, $execution->settlement()?->disposition);
        }
    }

}
