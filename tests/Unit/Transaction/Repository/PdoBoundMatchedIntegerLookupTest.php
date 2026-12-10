<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Error;
use Closure;
use LogicException;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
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
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationExecution as Execution;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationDriver;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationFailureRecorder as Recorder;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationOwnerRegistration;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationResourceFrame as Frame;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationTarget as Target;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt as Bound;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim as Claim;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionLease;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * The bound integer lookup (#132 STOP-2, DEC-055): normalization, the outside-range target, its locked read on the
 * deterministic driver, and the shared one-shot invocation of the bound attempt.
 *
 * Three kinds of connection are used, each named where it is used. The bound attempt's standalone calls use
 * constructor-less native PDOs: any driver access raises an Error, so a refusal raised before that Error was made in
 * memory, and an Error proves that the call reached the driver. The engine-level target cases (the empty-read and
 * settlement failure points included) use the deterministic scripted PDO with its exact call ledger. The frame and
 * authority cases run the actual owner, registry and bound attempt on a scripted connection whose Basic scope frame is
 * seeded through the registry exactly as its proven admission leaves it (SIMULATED: no native frame is created). The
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

    /**
     * Every failure point on the empty-read path of the shared engine, from the existing scripted fault seams: the
     * locking read's prepare, bind, execute, EOF fetch, EOF confirmation and cursor release, the continuity of the
     * window, the end control and its confirmation. Each case runs twice on a fresh scripted connection: once with the
     * ordinary in-range identity target and once with the outside-range target. An outside lookup never returns false
     * there: it fails exactly as the in-range absence fails (the same exact Throwable when one was injected, the same
     * stage, codes, settlement, evidence and controls) and no UPDATE is prepared.
     *
     * @return iterable<string, array{Ownership, Closure(MatchedMutationScriptedPdo): mixed}>
     */
    public static function emptyReadFailures(): iterable
    {
        $thrownExecute = new PDOException('read execute failed');
        $thrownExecute->errorInfo = ['HY000', 2013, 'lost'];
        $thrownFetch = new RuntimeException('external fetch failure');
        $thrownErrorCode = new RuntimeException('external errorCode failure');
        $thrownClose = new RuntimeException('external cursor release failure');
        foreach ([Ownership::Owned, Ownership::JoinHost] as $mode) {
            $end = $mode === Ownership::Owned ? 'rollback' : 'rollback-to';
            $cases = [
                'read prepare unacknowledged' => static fn(MatchedMutationScriptedPdo $pdo) => $pdo->faults['prepare:read'] = false,
                'read bind unacknowledged' => static fn(MatchedMutationScriptedPdo $pdo) => $pdo->faults['bind:read'] = false,
                'read execute unacknowledged' => static fn(MatchedMutationScriptedPdo $pdo) => $pdo->faults['execute:read'] = false,
                'read execute threw' => static fn(MatchedMutationScriptedPdo $pdo) => $pdo->faults['execute:read'] = $thrownExecute,
                'EOF fetch error' => static fn(MatchedMutationScriptedPdo $pdo) => $pdo->faults['fetch:read:1'] = false,
                'EOF fetch threw' => static fn(MatchedMutationScriptedPdo $pdo) => $pdo->faults['fetch:read:1'] = $thrownFetch,
                'EOF not confirmed' => static fn(MatchedMutationScriptedPdo $pdo) => $pdo->errorCodeValues['read'] = 'HY000',
                'EOF confirmation threw' => static fn(MatchedMutationScriptedPdo $pdo) => $pdo->errorCodeFaults['read'] = $thrownErrorCode,
                'cursor release unacknowledged' => static fn(MatchedMutationScriptedPdo $pdo) => $pdo->faults['close:read'] = false,
                'cursor release threw' => static fn(MatchedMutationScriptedPdo $pdo) => $pdo->faults['close:read'] = $thrownClose,
                'window transaction lost at the cursor release' => static fn(MatchedMutationScriptedPdo $pdo) => $pdo->hostLossAt = ['close:read:1'],
                "$end unacknowledged" => static fn(MatchedMutationScriptedPdo $pdo) => $pdo->faults[$end] = false,
                "$end not confirmed" => static fn(MatchedMutationScriptedPdo $pdo) => $pdo->faults["query:probe after $end"] = false,
            ];
            if ($mode === Ownership::JoinHost) {
                $cases['release unacknowledged'] = static fn(MatchedMutationScriptedPdo $pdo) => $pdo->faults['release'] = false;
            }
            foreach ($cases as $name => $arrange) {
                yield "{$mode->name}, $name" => [$mode, $arrange];
            }
        }
    }

    /**
     * @param Closure(MatchedMutationScriptedPdo): mixed $arrange
     *
     * @return array{Throwable|bool, array<string, mixed>, list<string>}
     */
    private static function runFaulted(Target $target, Ownership $mode, Closure $arrange): array
    {
        $pdo = new MatchedMutationScriptedPdo(active: $mode === Ownership::JoinHost);
        $pdo->errorMode = PDO::ERRMODE_EXCEPTION;
        $pdo->rows = [];
        $arrange($pdo);
        [$execution, $recorder] = self::engine($pdo);
        try {
            $outcome = $execution->runTarget($target, ['v' => 1], $mode);
        } catch (Throwable $failure) {
            $outcome = $failure;
        }
        $settlement = $execution->settlement();
        $evidence = $outcome instanceof Throwable && $settlement !== null ? $recorder->evidenceFor($outcome, $settlement) : null;

        $facts = [
            'class' => $outcome instanceof Throwable ? $outcome::class : 'result',
            'stage' => $outcome instanceof MatchedMutationExecutionException ? $outcome->failureStage : null,
            'codes' => $outcome instanceof MatchedMutationExecutionException ? [$outcome->sqlState, $outcome->driverCode] : null,
            'settlement' => $settlement,
            'evidence' => $evidence === null ? null : [$evidence->source, $evidence->site, $evidence->sqlState, $evidence->driverCode, $evidence->verifiedTargetExecuteDuplicate],
            'controls' => $pdo->controls,
        ];

        return [$outcome, $facts, $pdo->workloadSql];
    }

    /** @param Closure(MatchedMutationScriptedPdo): mixed $arrange */
    #[DataProvider('emptyReadFailures')]
    public function testAnOutsideLookupNeverReturnsFalseWhenAnyEmptyReadOrSettlementStepFails(Ownership $mode, Closure $arrange): void
    {
        $plan = self::uint32();
        [$inRange, $expected, $expectedWorkload] = self::runFaulted(Target::identity($plan, ['2']), $mode, $arrange);
        [$outside, $observed, $workload] = self::runFaulted(Target::outsideDeclaredRange($plan, '4294967296'), $mode, $arrange);

        self::assertInstanceOf(Throwable::class, $inRange, 'Control: the in-range absence fails at this point too.');
        self::assertInstanceOf(Throwable::class, $outside, 'An outside lookup is never false when a step fails.');
        if (! $inRange instanceof MatchedMutationExecutionException) {
            self::assertSame($inRange, $outside, 'The same exact injected Throwable escapes.');
        }
        self::assertEquals($expected, $observed, 'The same failure, settlement, evidence and controls as the in-range absence.');
        self::assertSame($expectedWorkload, $workload, 'The same statements were prepared.');
        foreach ($workload as $sql) {
            self::assertStringStartsNotWith('UPDATE', $sql, 'No UPDATE is prepared.');
        }
    }

    private static function registrationOf(Owner $owner): MatchedMutationOwnerRegistration
    {
        $read = Closure::bind(static fn(Owner $bound): ?MatchedMutationOwnerRegistration => $bound->registration, null, Owner::class);
        $registration = $read($owner);
        self::assertNotNull($registration);

        return $registration;
    }

    /**
     * A Basic scope frame of this owner, seeded through the registry exactly as its proven admission leaves it (the
     * owner's own entry requires the exact native class), as in PdoMatchedMutationCompositeLifecycleTest.
     *
     * @return array{Owner, MatchedMutationOwnerRegistration, Frame}
     */
    private static function basicFrame(MatchedMutationScriptedPdo $pdo): array
    {
        $owner = Owner::strictIdentity($pdo);
        $registration = self::registrationOf($owner);
        $frame = new Frame(false, false, Claim::acquireLease($pdo, $registration));
        self::assertTrue(Claim::openFrame($pdo, $frame, true));
        [$session] = (new MatchedMutationDriver($pdo))->inspect(Stage::Probe);
        $frame->session = $session;
        $pdo->calls = $pdo->trace = $pdo->controls = $pdo->controlSql = [];
        self::assertTrue(Claim::beginWork($pdo, $frame));

        return [$owner, $registration, $frame];
    }

    private static function scripted(bool $active = false): MatchedMutationScriptedPdo
    {
        $pdo = new MatchedMutationScriptedPdo($active);
        $pdo->errorMode = PDO::ERRMODE_EXCEPTION;

        return $pdo;
    }

    private static function lowPlan(): Plan
    {
        return new Plan('fixture', 'ledger', ['id' => Domain::integer(0, 999)], ['v']);
    }

    /**
     * Through the new entry, a fresh invocation that is refused (by its ownership, by its value or by its plan) is still
     * the latest operation of the current frame and invalidates an earlier cleanup candidate, while issuance alone and a
     * refused repeat of an already consumed attempt do not, in either mixed direction of the two public entries (an
     * attempt consumed by runByIdentity() repeated through runByIntegerLookup(), and the reverse).
     */
    public function testAFreshRefusedLookupInvalidatesTheFramesEarlierCandidateButARepeatDoesNot(): void
    {
        $repeats = ['lookup repeat of an identity-consumed attempt', 'identity repeat of a lookup-consumed attempt'];
        foreach (['control', 'refused ownership', 'refused value', 'refused plan', 'issuance only', ...$repeats] as $case) {
            $pdo = self::scripted();
            [$owner, $registration, $frame] = self::basicFrame($pdo);
            $consumed = $owner->newAttempt();
            self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::failure(static fn() => $case === $repeats[0]
                ? $consumed->runByIdentity($pdo, self::lowPlan(), 1, ['v' => 1], Ownership::JoinHost)
                : $consumed->runByIntegerLookup($pdo, self::lowPlan(), '4294967296', ['v' => 1], Ownership::JoinHost)));
            $first = new LogicException('first');
            $operation = Claim::acquireChildLease($pdo, $registration);
            Claim::releaseChildLease($pdo, $operation);
            Claim::offerCandidate($pdo, $operation, $first);
            self::assertSame($first, $frame->candidate, $case);

            $refusal = match ($case) {
                'refused ownership' => self::failure(static fn() => $owner->newAttempt()->runByIntegerLookup($pdo, self::lowPlan(), '4294967296', ['v' => 1], Ownership::JoinHost)),
                'refused value' => self::failure(static fn() => (new ReflectionMethod(Bound::class, 'runByIntegerLookup'))->invoke($owner->newAttempt(), $pdo, self::lowPlan(), '04294967296', ['v' => 1])),
                'refused plan' => self::failure(static fn() => $owner->newAttempt()->runByIntegerLookup($pdo, new Plan('fixture', 'ledger', ['code' => Domain::text()], ['v']), '4294967296', ['v' => 1])),
                $repeats[0] => self::failure(static fn() => $consumed->runByIntegerLookup($pdo, self::lowPlan(), '4294967296', ['v' => 1])),
                $repeats[1] => self::failure(static fn() => $consumed->runByIdentity($pdo, self::lowPlan(), 1, ['v' => 1])),
                default => null,
            };
            if ($case === 'issuance only') {
                $owner->newAttempt();
            }
            $fresh = in_array($case, ['refused ownership', 'refused value', 'refused plan'], true);
            if ($fresh) {
                self::assertInstanceOf(InvalidTransactionConfigurationException::class, $refusal, $case);
            } elseif (in_array($case, $repeats, true)) {
                self::assertInstanceOf(TransactionLifecycleException::class, $refusal, $case);
            }

            $cleanups = new CompositeCallCounter();
            $owner->stopAfterCompositeFailure($first, static function () use ($cleanups): void {
                ++$cleanups->calls;
            });
            self::assertSame($fresh ? 0 : 1, $cleanups->calls, $case);
            self::assertTrue($owner->isStopped(), $case);
            self::assertSame([], $pdo->calls, "$case: no driver call by the library.");
        }
    }

    /**
     * A fresh lookup while an earlier operation of the frame is pending is refused in memory as busy, never reaches the
     * driver, leaves that operation its own lease, and stays the frame's latest operation: the earlier operation's
     * authentic handback still succeeds but its candidate is not restored.
     */
    public function testAFreshLookupWhileAnOperationIsPendingIsRefusedAndKeepsThatOperationFromReopeningEligibility(): void
    {
        $pdo = self::scripted();
        [$owner, $registration, $frame] = self::basicFrame($pdo);
        $earlier = $owner->newAttempt();
        $lease = Claim::acquireChildLease($pdo, $registration);
        $fresh = $owner->newAttempt();
        $refusal = self::failure(static fn() => $fresh->runByIntegerLookup($pdo, self::lowPlan(), '4294967296', ['v' => 1]));

        self::assertInstanceOf(InvalidTransactionConfigurationException::class, $refusal);
        self::assertSame([Source::LibraryDetected, Site::AdmissionAuthority], [$owner->failureOf($fresh, $refusal)?->source, $owner->failureOf($fresh, $refusal)?->site]);
        self::assertSame(Disposition::NoAccess, $fresh->settlement()?->disposition);
        self::assertTrue(Claim::isChildLeaseCurrent($pdo, $lease), 'The earlier operation keeps its own lease and gate.');

        $first = new LogicException('the earlier operation\'s exact first');
        $handOff = Closure::bind(static function (Bound $bound) use ($registration, $pdo, $lease, $first): void {
            $bound->handOff($registration, $pdo, $lease, false, new MatchedMutationSettlementDTO(Effect::NoMatch, Transaction::RolledBack, Disposition::IdleConfirmed, null, null, null), $first, null, true, false);
        }, null, Bound::class);
        $handOff($earlier);

        self::assertSame(Disposition::IdleConfirmed, $earlier->settlement()?->disposition);
        self::assertFalse($owner->isStopped());
        self::assertTrue(Claim::isFrameGateOpen($pdo, $frame));
        self::assertNull($frame->candidate, 'The fresh lookup invalidated the earlier candidate.');
        self::assertSame([], $pdo->calls);
    }

    /**
     * Under a frame that already qualified the connection, a valid outside lookup whose own eligibility predicate fails
     * is a loss of the frame's resource: never false and never a NoAccess clearance, but a retired DiscardRequired with
     * the exact first. A fresh lookup on the stopped owner is then refused in memory, before any driver call.
     */
    public function testALostFrameQualificationIsNeverAnAbsenceAndAStoppedOwnerRefusesTheNextLookup(): void
    {
        $pdo = self::scripted();
        [$owner, , $frame] = self::basicFrame($pdo);
        $attempt = $owner->newAttempt();
        $failure = self::failure(static fn() => $attempt->runByIntegerLookup($pdo, self::lowPlan(), '4294967296', ['v' => 1]));

        self::assertInstanceOf(TransactionExecutionException::class, $failure);
        self::assertSame(Disposition::DiscardRequired, $attempt->settlement()?->disposition);
        self::assertSame(Effect::NotRun, $attempt->settlement()->operationOutcome);
        self::assertSame([Source::LibraryDetected, Site::AdmissionEligibility], [$owner->failureOf($attempt, $failure)?->source, $owner->failureOf($attempt, $failure)?->site]);
        self::assertTrue(Claim::isRetired($pdo));
        self::assertFalse(Claim::isFrameGateOpen($pdo, $frame));
        self::assertSame([], $pdo->controls, 'No transaction control was sent.');
        self::assertSame([], $pdo->workloadSql, 'No locking read and no UPDATE.');

        $pdo->calls = [];
        $next = $owner->newAttempt();
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::failure(static fn() => $next->runByIntegerLookup($pdo, self::lowPlan(), '4294967296', ['v' => 1])));
        self::assertSame(Disposition::NoAccess, $next->settlement()?->disposition);
        self::assertSame([], $pdo->calls, 'The stopped owner was refused before any driver call.');
        self::assertSame($attempt->settlement(), $owner->failureOf($attempt, $failure)?->settlement, 'The first record is unchanged.');
    }

    /**
     * Admission precedence through the new entry, all in memory: a repeat before everything; then the foreign
     * connection; then the ownership; then the plan and value validation; then the lease (a busy connection). Each
     * later refusal is reached only when every earlier condition holds.
     */
    public function testTheNewEntryKeepsTheAdmissionPrecedenceAndRefusesABusyConnectionBeforeAnyDriverCall(): void
    {
        $pdo = self::scripted();
        $owner = Owner::strictIdentity($pdo);
        $text = new Plan('fixture', 'ledger', ['code' => Domain::text()], ['v']);
        $invoke = static fn(Bound $attempt, PDO $connection, Plan $plan, mixed $identity, ?Ownership $ownership = null): Throwable => self::failure(
            static fn() => (new ReflectionMethod(Bound::class, 'runByIntegerLookup'))->invoke($attempt, $connection, $plan, $identity, ['v' => 1], $ownership),
        );
        $cases = [
            'foreign before ownership and validation' => [self::scripted(), $text, '01', Ownership::JoinHost, Site::AdmissionAuthority, 'The connection is not the owner\'s connection.'],
            'ownership before validation' => [$pdo, $text, '01', Ownership::JoinHost, Site::AdmissionValidation, 'A bound matched mutation attempt runs Owned outside a root transaction; JoinHost is refused.'],
            'plan before value' => [$pdo, $text, '01', null, Site::AdmissionValidation, 'An integer lookup requires a plan with exactly one integer identity column.'],
            'value' => [$pdo, self::lowPlan(), '01', null, Site::AdmissionValidation, 'An integer lookup value must be an exact canonical integer inside the BIGINT envelope.'],
        ];
        $held = Claim::acquireLease($pdo, self::registrationOf($owner));
        foreach ($cases as $name => [$connection, $plan, $identity, $ownership, $site, $message]) {
            $attempt = $owner->newAttempt();
            $refusal = $invoke($attempt, $connection, $plan, $identity, $ownership);
            self::assertInstanceOf(InvalidTransactionConfigurationException::class, $refusal, $name);
            self::assertSame($message, $refusal->getMessage(), $name);
            self::assertSame($site, $owner->failureOf($attempt, $refusal)?->site, $name);
            self::assertSame(Disposition::NoAccess, $attempt->settlement()?->disposition, $name);
        }

        $busy = $owner->newAttempt();
        $refusal = $invoke($busy, $pdo, self::lowPlan(), '4294967296');
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, $refusal, 'A valid outside lookup is refused as busy.');
        self::assertSame(Site::AdmissionAuthority, $owner->failureOf($busy, $refusal)?->site);
        self::assertTrue(Claim::isLeaseCurrent($pdo, $held), 'The holder keeps its lease.');
        self::assertFalse($owner->isStopped());
        self::assertSame([], $pdo->calls, 'Every refusal was made before any driver call.');
        Claim::releaseLease($pdo, $held);
    }

    /**
     * The common finalizer is shared, not duplicated: both public entries are one statement delegating to the same
     * private invocation, differing only in the lookup flag. The existing handoff witnesses of the bound attempt
     * (PdoBoundMatchedMutationAuthorityTest, PdoMatchedMutationCompositeLifecycleTest) therefore cover this entry too.
     */
    public function testBothPublicEntriesDelegateToTheOneSharedInvocation(): void
    {
        $source = (string) file_get_contents((string) (new ReflectionClass(Bound::class))->getFileName());
        foreach (['runByIdentity' => 'false', 'runByIntegerLookup' => 'true'] as $method => $flag) {
            $reflection = new ReflectionMethod(Bound::class, $method);
            $body = implode("\n", array_slice(explode("\n", $source), (int) $reflection->getStartLine() - 1, (int) $reflection->getEndLine() - (int) $reflection->getStartLine() + 1));
            self::assertSame(1, preg_match('/\)\: bool \{\s*return \$this->invoke\(\$pdo, \$plan, \$identity, \$assignments, \$ownership, ' . $flag . '\);\s*\}\z/', $body), $method);
        }
        self::assertSame(1, substr_count($source, '$this->handOff('), 'One terminal handoff call site, inside the shared invocation.');
    }
}
