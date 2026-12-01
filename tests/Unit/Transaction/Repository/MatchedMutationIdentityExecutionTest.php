<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO as Settlement;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException as Failure;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationExecution as Execution;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationTarget as Target;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/** The identity path on the deterministic driver fixture: predicate, binding, row proof and automatic ownership. */
final class MatchedMutationIdentityExecutionTest extends TestCase
{
    private static function composite(): Plan
    {
        return new Plan('fixture', 'rules', [
            'tenant_id' => Domain::integer(0, '18446744073709551615'),
            'code' => Domain::text(),
            'token' => Domain::binary(),
        ], ['effect']);
    }

    /** @param array<array-key, mixed> $identity */
    private static function target(array $identity): Target
    {
        $plan = self::composite();

        return Target::identity($plan, $plan->normalizeIdentity($identity));
    }

    private static function execute(Execution $execution, ?Ownership $ownership, int|string $tenant = 42): bool
    {
        $plan = self::composite();
        $values = $plan->normalizeIdentity(['tenant_id' => $tenant, 'code' => 'ABC-001', 'token' => "\0\xff\x01"]);

        return $execution->runTarget(Target::identity($plan, $values), ['effect' => 'deny'], $ownership);
    }

    public function testReadAndUpdateUseTheSameCompletePredicateAndLosslessBindings(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [[42, 'ABC-001', "\0\xff\x01"]];
        $execution = new Execution($pdo);

        self::assertTrue(self::execute($execution, Ownership::Owned));

        $predicate = '`tenant_id` = :k0 AND `code` = :k1 AND `token` = UNHEX(:k2)';
        self::assertSame("SELECT `tenant_id`, `code`, `token` FROM `fixture`.`rules` WHERE $predicate FOR UPDATE", $pdo->workloadSql[0]);
        self::assertSame("UPDATE `fixture`.`rules` SET `effect` = :value0 WHERE $predicate", $pdo->workloadSql[1]);
        $expected = [':k0' => [42, PDO::PARAM_INT], ':k1' => ['ABC-001', PDO::PARAM_STR], ':k2' => [bin2hex("\0\xff\x01"), PDO::PARAM_STR]];
        self::assertSame($expected, $pdo->workloadStatements['read']->bindings);
        $updateBindings = $pdo->workloadStatements['update']->bindings;
        self::assertSame($expected, array_intersect_key($updateBindings, $expected), 'The update binds the same identity values.');
        self::assertSame(['deny', PDO::PARAM_STR], $updateBindings[':value0']);
        self::assertSame(['begin', 'commit'], $pdo->controls);
    }

    /** @return iterable<string, array{int|string, int|string, int}> */
    public static function integerBindings(): iterable
    {
        yield 'inside the PHP range binds as an int' => [42, 42, PDO::PARAM_INT];
        yield 'PHP int maximum binds as an int' => [PHP_INT_MAX, PHP_INT_MAX, PDO::PARAM_INT];
        yield 'one above the PHP int maximum binds as exact text' => ['9223372036854775808', '9223372036854775808', PDO::PARAM_STR];
        yield 'unsigned maximum binds as exact text' => ['18446744073709551615', '18446744073709551615', PDO::PARAM_STR];
        yield 'two to the 53 plus one stays exact' => ['9007199254740993', 9007199254740993, PDO::PARAM_INT];
    }

    #[DataProvider('integerBindings')]
    public function testIntegerIdentityBindsLosslesslyByRange(int|string $given, int|string $bound, int $type): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [[$given, 'ABC-001', "\0\xff\x01"]];
        $execution = new Execution($pdo);

        self::assertTrue(self::execute($execution, Ownership::Owned, $given));
        self::assertSame([$bound, $type], $pdo->workloadStatements['read']->bindings[':k0']);
    }

    /** @return iterable<string, array{list<mixed>}> */
    public static function mismatchedRows(): iterable
    {
        yield 'integer of another value' => [[43, 'ABC-001', "\0\xff\x01"]];
        yield 'integer returned as float' => [[42.0, 'ABC-001', "\0\xff\x01"]];
        yield 'integer returned as non canonical text' => [['042', 'ABC-001', "\0\xff\x01"]];
        yield 'text column returned as a number' => [[42, 5, "\0\xff\x01"]];
        yield 'text column returned as null' => [[42, null, "\0\xff\x01"]];
        yield 'binary of other bytes' => [[42, 'ABC-001', "\0\xff\x02"]];
        yield 'binary returned as text of the hex' => [[42, 'ABC-001', bin2hex("\0\xff\x01")]];
        yield 'too few columns' => [[42, 'ABC-001']];
        yield 'too many columns' => [[42, 'ABC-001', "\0\xff\x01", 1]];
    }

    /** @param list<mixed> $row */
    #[DataProvider('mismatchedRows')]
    public function testARowThatDoesNotCarryTheExactIdentityNeverReachesTheUpdate(array $row): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [$row];
        $execution = new Execution($pdo);

        $failure = self::thrown(static fn() => self::execute($execution, Ownership::Owned));

        self::assertInstanceOf(Failure::class, $failure);
        self::assertSame(Stage::Read, $failure->failureStage);
        self::assertCount(1, $pdo->workloadSql, 'No UPDATE was prepared.');
        self::assertSame(['begin', 'rollback'], $pdo->controls);
    }

    /**
     * The library verifies only what the locked read can show, and it does not certify the schema. These cases pin
     * where that boundary lies when the driver stringifies fetched values, which the Host may legitimately enable.
     */
    public function testFetchTypingBoundsWhatTheLockedReadCanShow(): void
    {
        $plan = new Plan('fixture', 'rules', ['tenant_id' => Domain::integer(0, '18446744073709551615'), 'code' => Domain::text()], ['effect']);
        // A correctly declared integer is proven whether the driver returns an int or its decimal text.
        self::assertTrue(self::runRow($plan, [42, 'ABC'], 'ABC'));
        self::assertTrue(self::runRow($plan, ['42', 'ABC'], 'ABC'), 'ATTR_STRINGIFY_FETCHES returns integers as text and the proof still holds.');
        // A text domain over a numeric column is only visible when the driver returns the number as a number.
        self::assertInstanceOf(Failure::class, self::thrown(static fn() => self::runRow($plan, [42, 1000], '1e3')), 'An int fetched for a text domain contradicts the domain.');
        self::assertTrue(self::runRow($plan, [42, '1000'], '1e3'), 'A stringified numeric column cannot be told from text by the fetch: the Host-reviewed schema is the guarantee.');
    }

    /**
     * Under the Host's PDO::NULL_EMPTY_STRING a zero-length string is fetched as null. That null is restored only
     * when the transformation is in effect and only for what it can produce: any other null stays a contradiction.
     *
     * @return iterable<string, array{int, list<mixed>, array<string, mixed>, bool}>
     */
    public static function nullFetches(): iterable
    {
        $key = ['tenant_id' => 42, 'code' => '', 'token' => ''];
        yield 'empty text and binary under the transformation' => [PDO::NULL_EMPTY_STRING, [42, null, null], $key, true];
        yield 'empty text only under the transformation' => [PDO::NULL_EMPTY_STRING, [42, null, 'x'], ['tenant_id' => 42, 'code' => '', 'token' => 'x'], true];
        yield 'null text without the transformation' => [PDO::NULL_NATURAL, [42, null, ''], $key, false];
        yield 'null binary without the transformation' => [PDO::NULL_NATURAL, [42, '', null], $key, false];
        yield 'null binary for requested non-empty bytes' => [PDO::NULL_EMPTY_STRING, [42, '', null], ['tenant_id' => 42, 'code' => '', 'token' => 'x'], false];
        yield 'null integer under the transformation' => [PDO::NULL_EMPTY_STRING, [null, '', ''], $key, false];
        yield 'conversion of null to empty is not the transformation' => [PDO::NULL_TO_STRING, [42, null, ''], $key, false];
    }

    /**
     * @param list<mixed> $row
     * @param array<string, mixed> $identity
     */
    #[DataProvider('nullFetches')]
    public function testANullFetchIsRestoredOnlyWhenTheHostTransformationExplainsIt(int $oracleNulls, array $row, array $identity, bool $accepted): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->oracleNulls = $oracleNulls;
        $pdo->rows = [$row];
        $plan = self::composite();
        $run = static fn(): bool => (new Execution($pdo))->runTarget(Target::identity($plan, $plan->normalizeIdentity($identity)), ['effect' => 'deny'], null);

        if ($accepted) {
            self::assertTrue($run());
            self::assertSame(2, count($pdo->workloadSql), 'The UPDATE follows the proof.');
        } else {
            self::assertInstanceOf(Failure::class, self::thrown($run));
            self::assertCount(1, $pdo->workloadSql, 'A contradiction is refused before the UPDATE.');
        }
    }

    public function testTextIdentityIsTheColumnsOwnEqualityNotAPhpByteComparison(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        // A case-insensitive column returns the stored spelling, which differs from the requested one.
        $pdo->rows = [[42, 'abc-001', "\0\xff\x01"]];
        $execution = new Execution($pdo);

        self::assertTrue(self::execute($execution, Ownership::Owned));
    }

    public function testSecondRowIsRefusedBeforeTheUpdate(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [[42, 'ABC-001', "\0\xff\x01"], [42, 'ABC-001', "\0\xff\x01"]];
        $execution = new Execution($pdo);

        $failure = self::thrown(static fn() => self::execute($execution, Ownership::Owned));

        self::assertInstanceOf(Failure::class, $failure);
        self::assertSame(Stage::Read, $failure->failureStage);
        self::assertCount(1, $pdo->workloadSql);
    }

    public function testAbsenceSendsNoUpdateAndSettlesFalse(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [];
        $execution = new Execution($pdo);

        self::assertFalse(self::execute($execution, null));
        self::assertCount(1, $pdo->workloadSql);
        self::assertSame(['begin', 'rollback'], $pdo->controls);
        self::assertSettlement($execution, Effect::NoMatch, Transaction::RolledBack, Disposition::IdleConfirmed);
    }

    public function testAutomaticOwnershipChoosesOwnedOnAStableIdleAutocommitSession(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [[42, 'ABC-001', "\0\xff\x01"]];
        $execution = new Execution($pdo);

        self::assertTrue(self::execute($execution, null));
        self::assertSame(['begin', 'commit'], $pdo->controls);
        self::assertSettlement($execution, Effect::Committed, Transaction::Committed, Disposition::IdleConfirmed);
        self::assertFalse($pdo->inTransaction());
    }

    public function testAutomaticOwnershipChoosesJoinHostOnAStableActiveTransaction(): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->rows = [[42, 'ABC-001', "\0\xff\x01"]];
        $execution = new Execution($pdo);

        self::assertTrue(self::execute($execution, null));
        self::assertSame(['savepoint', 'release'], $pdo->controls);
        self::assertSettlement($execution, Effect::PendingHost, Transaction::HostActive, Disposition::HostActiveConfirmed);
        self::assertTrue($pdo->inTransaction(), 'A true in JoinHost is pending in the Host transaction, not durable.');
    }

    public function testAutomaticOwnershipRefusesAnIdleAutocommitOffSessionWithoutWork(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->autocommit = 0;
        $execution = new Execution($pdo);

        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::thrown(static fn() => self::execute($execution, null)));
        self::assertSettlement($execution, Effect::NotRun, Transaction::NotObserved, Disposition::NoAccess, Stage::Admission);
        self::assertSame([], $pdo->workloadSql);
        self::assertSame([], $pdo->controls, 'The mode is never changed to Owned after a refusal.');
    }

    public function testAutomaticOwnershipTreatsALostHostTransactionAsLossNotAChoice(): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: true);
        $pdo->hostLossAt = ['query:probe:1'];
        $execution = new Execution($pdo);

        self::assertInstanceOf(Failure::class, self::thrown(static fn() => self::execute($execution, null)));
        self::assertSettlement($execution, Effect::NotRun, Transaction::HostLost, Disposition::DiscardRequired, Stage::Probe);
        self::assertSame([], $pdo->workloadSql);
        self::assertSame([], $pdo->controls, 'No Owned fallback after the Host transaction vanished.');
    }

    public function testAutomaticOwnershipRefusesATransactionThatAppearsDuringAdmission(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->hostStartAt = ['query:probe:1'];
        $execution = new Execution($pdo);

        self::assertInstanceOf(Failure::class, self::thrown(static fn() => self::execute($execution, null)));
        self::assertSettlement($execution, Effect::NotRun, Transaction::Unknown, Disposition::DiscardRequired, Stage::Probe);
        self::assertSame([], $pdo->workloadSql);
        self::assertSame([], $pdo->controls);
    }

    /**
     * A change between the hint and the probes is alias activity or loss, never a mode choice. Every identity mode,
     * automatic or explicit, must refuse it before transaction control, even when the final state happens to match.
     *
     * @return iterable<string, array{Ownership|null, bool, string}>
     */
    public static function unstableAdmissions(): iterable
    {
        foreach (['automatic' => null, 'Owned' => Ownership::Owned, 'JoinHost' => Ownership::JoinHost] as $mode => $ownership) {
            foreach (['query:probe:1', 'query:isolation:1'] as $event) {
                yield "$mode, idle becomes active at $event" => [$ownership, false, $event];
                yield "$mode, active becomes idle at $event" => [$ownership, true, $event];
            }
        }
    }

    #[DataProvider('unstableAdmissions')]
    public function testAnyModeRefusesAStateThatChangesDuringAdmissionBeforeAnyControlOrWork(?Ownership $ownership, bool $startsActive, string $event): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: $startsActive);
        $pdo->rows = [[42, 'ABC-001', "\0\xff\x01"]];
        if ($startsActive) {
            $pdo->hostLossAt = [$event];
        } else {
            $pdo->hostStartAt = [$event];
        }
        $execution = new Execution($pdo);

        $failure = self::thrown(static fn() => self::execute($execution, $ownership));

        self::assertInstanceOf(Failure::class, $failure);
        self::assertSame(Stage::Probe, $failure->failureStage);
        self::assertSettlement(
            $execution,
            Effect::NotRun,
            $startsActive ? Transaction::HostLost : Transaction::Unknown,
            Disposition::DiscardRequired,
            Stage::Probe,
        );
        self::assertSame([], $pdo->controls, 'No transaction control, so the unstable state is never adopted or ended.');
        self::assertSame([], $pdo->workloadSql, 'No work is read or written.');
    }

    public function testPublishedPathKeepsItsAdmissionOrderAndDoesNotReadTheActivityHintBeforeAnOwnedProbe(): void
    {
        $pdo = new MatchedMutationScriptedPdo();
        $execution = new Execution($pdo);
        $plan = new \Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan('fixture', 'ledger', 'scope_id', ['title']);

        self::assertTrue($execution->run($plan, 7, ['title' => 'x'], Ownership::Owned));
        self::assertSame('query:probe', $pdo->trace[0], 'The published Owned path probes first; its hint is not read before admission.');

        $joined = new MatchedMutationScriptedPdo(active: true);
        self::assertTrue((new Execution($joined))->run($plan, 7, ['title' => 'x'], Ownership::JoinHost));
        self::assertSame(['hint', 'query:probe'], array_slice($joined->trace, 0, 2), 'The published JoinHost path reads the hint, then probes.');

        $identity = new MatchedMutationScriptedPdo();
        $identity->rows = [[42, 'ABC-001', "\0\xff\x01"]];
        self::execute(new Execution($identity), Ownership::Owned);
        self::assertSame(['hint', 'query:probe'], array_slice($identity->trace, 0, 2), 'The identity path reads the hint before the probes in every mode.');
    }

    /** @return iterable<string, array{Ownership, bool}> */
    public static function explicitMismatches(): iterable
    {
        yield 'explicit Owned inside a Host transaction' => [Ownership::Owned, true];
        yield 'explicit JoinHost on an idle session' => [Ownership::JoinHost, false];
    }

    #[DataProvider('explicitMismatches')]
    public function testExplicitOwnershipThatDoesNotMatchTheStateIsRefusedWithoutFallback(Ownership $ownership, bool $active): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: $active);
        $execution = new Execution($pdo);

        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::thrown(static fn() => self::execute($execution, $ownership)));
        self::assertSettlement($execution, Effect::NotRun, Transaction::NotObserved, Disposition::NoAccess, Stage::Admission);
        self::assertSame([], $pdo->workloadSql);
        self::assertSame([], $pdo->controls);
    }

    /** @return iterable<string, array{Ownership|null, bool, list<string>, Effect}> */
    public static function updateFailures(): iterable
    {
        yield 'automatic Owned' => [null, false, ['begin', 'rollback'], Effect::RolledBack];
        yield 'explicit Owned' => [Ownership::Owned, false, ['begin', 'rollback'], Effect::RolledBack];
        yield 'automatic JoinHost' => [null, true, ['savepoint', 'rollback-to', 'release'], Effect::LocalUndone];
        yield 'explicit JoinHost' => [Ownership::JoinHost, true, ['savepoint', 'rollback-to', 'release'], Effect::LocalUndone];
    }

    /**
     * The shared window settles a failed identity UPDATE exactly as the published path does: the first
     * failure keeps its numeric diagnostic, only this operation is undone, and nothing is retried.
     *
     * @param list<string> $controls
     */
    #[DataProvider('updateFailures')]
    public function testFailedIdentityUpdateIsSettledByTheSharedWindow(?Ownership $ownership, bool $active, array $controls, Effect $effect): void
    {
        $pdo = new MatchedMutationScriptedPdo(active: $active);
        $pdo->rows = [[42, 'ABC-001', "\0\xff\x01"]];
        $pdo->faults['execute:update'] = false;
        $execution = new Execution($pdo);

        $failure = self::thrown(static fn() => self::execute($execution, $ownership));

        self::assertInstanceOf(Failure::class, $failure);
        self::assertSame(Stage::Update, $failure->failureStage);
        self::assertSame($controls, $pdo->controls);
        self::assertSame($effect, $execution->settlement()?->operationOutcome);
        self::assertCount(2, $pdo->workloadSql, 'The UPDATE is attempted once and never retried.');
    }

    public function testLegacyTargetKeepsItsExactSqlAndBinding(): void
    {
        $target = Target::legacy(new \Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan('fixture', 'ledger', 'scope_id', ['title']), 7);

        self::assertSame('`scope_id`', $target->selectList());
        self::assertSame('`scope_id` = :key', $target->predicate());
        self::assertSame([':key' => 7], $target->bindings());
    }

    public function testIdentityTargetNeverEmbedsAValueInSql(): void
    {
        $target = self::target(['tenant_id' => 42, 'code' => "x' OR '1'='1", 'token' => 'b']);

        self::assertStringNotContainsString('OR', $target->predicate());
        self::assertStringNotContainsString('42', $target->predicate());
        self::assertSame("x' OR '1'='1", $target->bindings()[':k1']);
    }

    /** @param list<mixed> $row */
    private static function runRow(Plan $plan, array $row, mixed $code): bool
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [$row];

        return (new Execution($pdo))->runTarget(Target::identity($plan, $plan->normalizeIdentity(['tenant_id' => 42, 'code' => $code])), ['effect' => 'deny'], null);
    }

    private static function assertSettlement(
        Execution $execution,
        Effect $effect,
        Transaction $transaction,
        Disposition $disposition,
        ?Stage $stage = null,
    ): void {
        $settlement = $execution->settlement();
        self::assertInstanceOf(Settlement::class, $settlement);
        self::assertSame($effect, $settlement->operationOutcome);
        self::assertSame($transaction, $settlement->transactionOutcome);
        self::assertSame($disposition, $settlement->disposition);
        self::assertSame($stage, $settlement->failureStage);
    }

    private static function thrown(callable $run): Throwable
    {
        try {
            $run();
        } catch (Throwable $failure) {
            return $failure;
        }
        self::fail('The attempted operation unexpectedly produced a normal result.');
    }
}
