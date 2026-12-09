<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Error;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationExecution as Execution;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationFailureRecorder as Recorder;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationTarget as Target;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt as Bound;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim as Claim;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SensitiveParameter;
use Throwable;

/**
 * The bound integer lookup (#132 STOP-2, DEC-055): normalization, the outside-range target, its locked read on the
 * deterministic driver, and the shared one-shot invocation of the bound attempt.
 *
 * The bound attempt's connections here are constructor-less native PDOs: any driver access raises an Error, so a
 * refusal raised before that Error was made in memory, and an Error proves that the call reached the driver. The
 * actual locked read and settlement on MySQL and MariaDB are in the Integration suite.
 */
final class PdoBoundMatchedIntegerLookupTest extends TestCase
{
    private const UINT32_MAX = '4294967295';

    private static function pdo(): PDO
    {
        return (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
    }

    private static function uint32(): Plan
    {
        return new Plan('fixture', 'languages', ['id' => Domain::integer(0, self::UINT32_MAX)], ['v']);
    }

    private static function failure(callable $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $failure) {
            return $failure;
        }
        self::fail('A failure was expected.');
    }

    /** @return iterable<string, array{Plan, mixed, string, bool}> */
    public static function lookups(): iterable
    {
        $uint32 = self::uint32();
        $int32 = new Plan('fixture', 't', ['id' => Domain::integer('-2147483648', '2147483647')], ['v']);
        $int64 = new Plan('fixture', 't', ['id' => Domain::integer('-9223372036854775808', '9223372036854775807')], ['v']);
        $uint64 = new Plan('fixture', 't', ['id' => Domain::integer(0, '18446744073709551615')], ['v']);

        yield 'UINT32 zero' => [$uint32, 0, '0', false];
        yield 'UINT32 maximum as an int' => [$uint32, 4294967295, self::UINT32_MAX, false];
        yield 'UINT32 maximum as a string' => [$uint32, self::UINT32_MAX, self::UINT32_MAX, false];
        yield 'UINT32 maximum + 1 as an int' => [$uint32, 4294967296, '4294967296', true];
        yield 'UINT32 maximum + 1 as a string' => [$uint32, '4294967296', '4294967296', true];
        yield 'UINT32 -1, no new positivity rule' => [$uint32, -1, '-1', true];
        yield 'UINT32 maximum + 1 as the one-column map' => [$uint32, ['id' => '4294967296'], '4294967296', true];
        yield 'INT32 negative valid' => [$int32, -1, '-1', false];
        yield 'INT32 lower bound' => [$int32, '-2147483648', '-2147483648', false];
        yield 'INT32 upper bound + 1' => [$int32, 2147483648, '2147483648', true];
        yield 'INT32 lower bound - 1' => [$int32, '-2147483649', '-2147483649', true];
        yield 'BIGINT maximum' => [$int64, PHP_INT_MAX, '9223372036854775807', false];
        yield 'BIGINT maximum + 1' => [$int64, '9223372036854775808', '9223372036854775808', true];
        yield 'BIGINT minimum' => [$int64, PHP_INT_MIN, '-9223372036854775808', false];
        yield 'BIGINT UNSIGNED maximum' => [$uint64, '18446744073709551615', '18446744073709551615', false];
        yield 'BIGINT UNSIGNED -1' => [$uint64, -1, '-1', true];
        yield 'BIGINT UNSIGNED envelope minimum' => [$uint64, '-9223372036854775808', '-9223372036854775808', true];
    }

    /** The out-of-range flag is computed from the plan's declared domain, never chosen by the caller. */
    #[DataProvider('lookups')]
    public function testNormalizationKeepsTheDeclaredRangeAndComputesTheOutsideFlag(Plan $plan, mixed $given, string $canonical, bool $outside): void
    {
        self::assertSame([$canonical, $outside], $plan->normalizeIntegerLookup($given));
        if ($outside) {
            self::assertInstanceOf(
                InvalidTransactionConfigurationException::class,
                self::failure(static fn() => $plan->normalizeIdentity($given)),
                'The default identity normalization still refuses a value outside the declared range.',
            );
        } else {
            self::assertSame([$canonical], $plan->normalizeIdentity($given), 'Inside the range both normalizations agree.');
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformed(): iterable
    {
        foreach (['01', '+1', '1e3', ' 1', '1 ', '-0', '0x10', '', '1.0', "1\n", '18446744073709551616', '-9223372036854775809'] as $text) {
            yield 'text ' . json_encode($text) => [$text];
        }
        yield 'float' => [1.0];
        yield 'bool' => [true];
        yield 'null' => [null];
        yield 'object' => [new \stdClass()];
        yield 'empty map' => [[]];
        yield 'misnamed map' => [['ID' => 1]];
        yield 'extra map entry' => [['id' => 1, 'v' => 2]];
        yield 'list' => [[1]];
    }

    #[DataProvider('malformed')]
    public function testMalformedAndOutOfEnvelopeValuesAreRefused(mixed $given): void
    {
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::failure(static fn() => self::uint32()->normalizeIntegerLookup($given)));
    }

    /** @return iterable<string, array{Plan}> */
    public static function ineligiblePlans(): iterable
    {
        yield 'composite' => [new Plan('fixture', 't', ['a' => Domain::integer(0, 9), 'b' => Domain::integer(0, 9)], ['v'])];
        yield 'text' => [new Plan('fixture', 't', ['code' => Domain::text()], ['v'])];
        yield 'binary' => [new Plan('fixture', 't', ['token' => Domain::binary()], ['v'])];
    }

    /** The plan shape is checked before the identity, so even a perfect integer is refused for such a plan. */
    #[DataProvider('ineligiblePlans')]
    public function testOnlyAOneColumnIntegerPlanQualifies(Plan $plan): void
    {
        $failure = self::failure(static fn() => $plan->normalizeIntegerLookup(1));

        self::assertInstanceOf(InvalidTransactionConfigurationException::class, $failure);
        self::assertSame('An integer lookup requires a plan with exactly one integer identity column.', $failure->getMessage());
    }

    public function testTheOutsideTargetSendsTheSamePredicateAndLosslessBindingButRefusesEveryRow(): void
    {
        $plan = self::uint32();
        foreach (['4294967296', '-1', '18446744073709551615'] as $value) {
            $outside = Target::outsideDeclaredRange($plan, $value);
            $ordinary = Target::identity($plan, [$value]);
            self::assertSame($ordinary->predicate(), $outside->predicate());
            self::assertSame($ordinary->selectList(), $outside->selectList());
            self::assertSame($ordinary->bindings(), $outside->bindings(), 'The same lossless typed binding: int when exact, else text.');

            $ordinary->verifyRow([(string) $value]);
            foreach ([[(string) $value], [(int) $value], [0], ['other'], []] as $row) {
                $refused = self::failure(static fn() => $outside->verifyRow($row));
                self::assertInstanceOf(MatchedMutationExecutionException::class, $refused, 'Even the exact canonical value is refused.');
                self::assertSame(Stage::Read, $refused->failureStage);
            }
        }
        self::assertSame([':k0' => 4294967296], Target::outsideDeclaredRange($plan, '4294967296')->bindings());
        self::assertSame([':k0' => '18446744073709551615'], Target::outsideDeclaredRange($plan, '18446744073709551615')->bindings());
    }

    /** @return array{Execution, Recorder} */
    private static function engine(MatchedMutationScriptedPdo $pdo): array
    {
        $recorder = new Recorder();

        return [new Execution($pdo, null, $recorder), $recorder];
    }

    public function testAnEmptyOutsideReadIsTheOrdinaryAbsenceWithNoUpdate(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [];
        [$execution] = self::engine($pdo);

        self::assertFalse($execution->runTarget(Target::outsideDeclaredRange(self::uint32(), '4294967296'), ['v' => 1], Ownership::Owned));

        self::assertSame(['SELECT `id` FROM `fixture`.`languages` WHERE `id` = :k0 FOR UPDATE'], $pdo->workloadSql, 'Only the actual locking read; no UPDATE was prepared.');
        self::assertSame([':k0' => [4294967296, PDO::PARAM_INT]], $pdo->workloadStatements['read']->bindings);
        self::assertSame(['begin', 'rollback'], $pdo->controls);
        $settlement = $execution->settlement();
        self::assertSame(Effect::NoMatch, $settlement?->operationOutcome);
        self::assertSame(Transaction::RolledBack, $settlement->transactionOutcome);
        self::assertSame(Disposition::IdleConfirmed, $settlement->disposition);
        self::assertNull($settlement->failureStage);
    }

    public function testAPositiveControlInsideTheRangeDoesReachTheUpdate(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [[4294967295]];
        [$execution] = self::engine($pdo);
        [$value] = self::uint32()->normalizeIntegerLookup(self::UINT32_MAX);

        self::assertTrue($execution->runTarget(Target::identity(self::uint32(), [$value]), ['v' => 1], Ownership::Owned));
        self::assertSame('UPDATE `fixture`.`languages` SET `v` = :value0 WHERE `id` = :k0', $pdo->workloadSql[1]);
        self::assertSame(['begin', 'commit'], $pdo->controls);
    }

    /** @return iterable<string, array{list<mixed>}> */
    public static function returnedRows(): iterable
    {
        yield 'the exact canonical value as an int' => [[4294967296]];
        yield 'the exact canonical value as text' => [['4294967296']];
        yield 'another value' => [[7]];
    }

    /**
     * A wider schema than declared can return a row for the outside value. It is refused at the read validation, as
     * the library's own detection, before any UPDATE, and the existing recovery ends the owned window.
     *
     * @param list<mixed> $row
     */
    #[DataProvider('returnedRows')]
    public function testAnyRowReturnedOutsideTheDeclaredRangeIsRefusedBeforeTheUpdate(array $row): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [$row];
        [$execution, $recorder] = self::engine($pdo);

        $failure = self::failure(static fn() => $execution->runTarget(Target::outsideDeclaredRange(self::uint32(), '4294967296'), ['v' => 1], Ownership::Owned));

        self::assertInstanceOf(MatchedMutationExecutionException::class, $failure);
        self::assertSame(Stage::Read, $failure->failureStage);
        self::assertNull($failure->sqlState, 'No driver code is invented.');
        self::assertNull($failure->driverCode);
        self::assertCount(1, $pdo->workloadSql, 'No UPDATE was prepared.');
        self::assertSame(['begin', 'rollback'], $pdo->controls, 'The existing recovery ended the owned window.');
        $settlement = $execution->settlement();
        self::assertNotNull($settlement);
        self::assertSame(Effect::NoWrite, $settlement->operationOutcome);
        self::assertSame(Transaction::RolledBack, $settlement->transactionOutcome);
        self::assertSame(Stage::Read, $settlement->failureStage);
        $evidence = $recorder->evidenceFor($failure, $settlement);
        self::assertSame(Source::LibraryDetected, $evidence->source);
        self::assertSame(Site::TargetReadValidation, $evidence->site);
        self::assertNull($evidence->sqlState);
        self::assertNull($evidence->driverCode);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
    }

    public function testInsideAHostTransactionTheOutsideAbsenceUndoesOnlyItsLocalWindow(): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->rows = [];
        [$execution] = self::engine($pdo);

        self::assertFalse($execution->runTarget(Target::outsideDeclaredRange(self::uint32(), '-1'), ['v' => 1], Ownership::JoinHost));

        self::assertCount(1, $pdo->workloadSql);
        self::assertNotContains('rollback', $pdo->controls, 'The Host transaction is never ended.');
        self::assertNotContains('commit', $pdo->controls);
        self::assertSame(Disposition::HostActiveConfirmed, $execution->settlement()?->disposition);
        self::assertSame(Effect::NoMatch, $execution->settlement()->operationOutcome);
        self::assertTrue($pdo->inTransaction());
    }

    /** @return iterable<string, array{Plan, mixed}> */
    public static function boundRefusals(): iterable
    {
        yield 'text plan' => [new Plan('s', 't', ['code' => Domain::text()], ['v']), 'abc'];
        yield 'padded text' => [self::uint32(), '01'];
        yield 'float' => [self::uint32(), 4294967296.0];
        yield 'beyond the envelope' => [self::uint32(), '18446744073709551616'];
    }

    #[DataProvider('boundRefusals')]
    public function testTheBoundEntryRefusesAnIneligiblePlanOrValueBeforeAuthority(Plan $plan, mixed $identity): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        // The identity is mixed at runtime so that a weak caller is refused, not coerced: reach it as such.
        $failure = self::failure(static fn() => (new ReflectionMethod(Bound::class, 'runByIntegerLookup'))->invoke($attempt, $pdo, $plan, $identity, ['v' => 1]));

        self::assertInstanceOf(InvalidTransactionConfigurationException::class, $failure);
        self::assertSame(Disposition::NoAccess, $attempt->settlement()?->disposition);
        self::assertSame(Source::LibraryDetected, $owner->failureOf($attempt, $failure)?->source);
        self::assertSame(Site::AdmissionValidation, $owner->failureOf($attempt, $failure)->site);
        self::assertFalse(Claim::exists($pdo), 'Nothing was claimed.');
    }

    /**
     * The same outside value is refused by runByIdentity at admission, while the integer lookup admits it and reaches
     * the driver (the constructor-less PDO's first attribute read raises an Error) under the owner's lease.
     */
    public function testTheBoundEntryAdmitsAnOutsideValueAndReachesTheDriverWhereTheIdentityEntryRefuses(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);

        $identity = $owner->newAttempt();
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::failure(static fn() => $identity->runByIdentity($pdo, self::uint32(), '4294967296', ['v' => 1])));
        self::assertSame(Disposition::NoAccess, $identity->settlement()?->disposition);

        $lookup = $owner->newAttempt();
        $reached = self::failure(static fn() => $lookup->runByIntegerLookup($pdo, self::uint32(), '4294967296', ['v' => 1]));
        self::assertInstanceOf(Error::class, $reached);
        self::assertSame(Source::ExternalCallThrew, $owner->failureOf($lookup, $reached)?->source);
        self::assertSame(Site::AdmissionDriverAttribute, $owner->failureOf($lookup, $reached)->site);
    }

    /** @return iterable<string, array{string, string}> */
    public static function crossEntries(): iterable
    {
        yield 'identity, then lookup' => ['runByIdentity', 'runByIntegerLookup'];
        yield 'lookup, then identity' => ['runByIntegerLookup', 'runByIdentity'];
        yield 'lookup, then lookup' => ['runByIntegerLookup', 'runByIntegerLookup'];
    }

    #[DataProvider('crossEntries')]
    public function testBothEntriesShareOneConsumedInvocationAndARepeatKeepsTheFirstRecord(string $first, string $second): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $original = self::failure(static fn() => $attempt->{$first}($pdo, self::uint32(), 1, ['v' => 1], Ownership::JoinHost));
        $receipt = $attempt->settlement();
        $evidence = $owner->failureOf($attempt, $original);
        self::assertNotNull($receipt);
        self::assertNotNull($evidence);

        // Another PDO would be a foreign-binding refusal and any driver access an Error: the repeat is refused before both.
        $repeat = self::failure(static fn() => $attempt->{$second}(self::pdo(), self::uint32(), 1, ['v' => 1]));

        self::assertInstanceOf(TransactionLifecycleException::class, $repeat);
        self::assertSame($receipt, $attempt->settlement(), 'The first receipt is unchanged.');
        self::assertSame($evidence, $owner->failureOf($attempt, $original), 'The first evidence is unchanged.');
        self::assertNull($owner->failureOf($attempt, $repeat), 'A repeat refusal is not the first failure.');
        self::assertFalse(Claim::exists($pdo));
    }

    public function testAnUnissuedAttemptIsRefusedBeforeAnyDriverAccess(): void
    {
        $unissued = (new ReflectionClass(Bound::class))->newInstanceWithoutConstructor();

        self::assertInstanceOf(TransactionLifecycleException::class, self::failure(static fn() => $unissued->runByIntegerLookup(self::pdo(), self::uint32(), 1, ['v' => 1])));
        self::assertNull($unissued->settlement());
    }

    public function testTheEntryMirrorsRunByIdentityAndMarksItsCarriersSensitive(): void
    {
        $lookup = new ReflectionMethod(Bound::class, 'runByIntegerLookup');
        $identity = new ReflectionMethod(Bound::class, 'runByIdentity');
        self::assertTrue($lookup->isPublic() && ! $lookup->isStatic());
        self::assertSame((string) $identity->getReturnType(), (string) $lookup->getReturnType());
        self::assertSame(
            array_map(static fn(\ReflectionParameter $p): string => $p->getName() . ':' . $p->getType() . ($p->isDefaultValueAvailable() ? '=' . var_export($p->getDefaultValue(), true) : ''), $identity->getParameters()),
            array_map(static fn(\ReflectionParameter $p): string => $p->getName() . ':' . $p->getType() . ($p->isDefaultValueAvailable() ? '=' . var_export($p->getDefaultValue(), true) : ''), $lookup->getParameters()),
        );
        foreach (['runByIntegerLookup', 'invoke'] as $name) {
            $method = new ReflectionMethod(Bound::class, $name);
            foreach (['pdo', 'identity', 'assignments'] as $carrier) {
                $parameter = array_values(array_filter($method->getParameters(), static fn(\ReflectionParameter $p): bool => $p->getName() === $carrier))[0];
                self::assertCount(1, $parameter->getAttributes(SensitiveParameter::class), "$name \$$carrier");
            }
        }
    }

    /** With exception arguments enabled, neither the identity nor an assigned value appears in a library frame. */
    public function testNoIdentityOrAssignedValueAppearsInTheLibraryFramesOfTheTrace(): void
    {
        $previous = (string) ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $pdo = self::pdo();
            $failure = self::failure(static fn() => Owner::strictIdentity($pdo)->newAttempt()->runByIntegerLookup($pdo, self::uint32(), '4294967296123', ['v' => 'SECRET-EFFECT-11d']));
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }

        $source = dirname(__DIR__, 4) . '/src/';
        $rendered = '';
        foreach ($failure->getTrace() as $frame) {
            $class = $frame['class'] ?? '';
            if (isset($frame['file']) && str_starts_with($frame['file'], $source) && str_starts_with($class, 'Maatify\\PhpPersistence\\') && ! str_starts_with($class, 'Maatify\\PhpPersistence\\Tests\\')) {
                $rendered .= print_r(array_map(
                    static fn(mixed $argument): mixed => $argument instanceof \Closure || $argument instanceof PDO || $argument instanceof PDOStatement ? $argument::class : $argument,
                    $frame['args'] ?? [],
                ), true);
            }
        }
        self::assertStringContainsString('SensitiveParameterValue', $rendered, 'The protected frames are present.');
        self::assertStringNotContainsString('4294967296123', $rendered);
        self::assertStringNotContainsString('SECRET-EFFECT-11d', $rendered);
    }
}
