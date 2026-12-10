<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum as Outcome;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt as Bound;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * Actual production entry points on a real engine for the bound integer lookup (#132 STOP-2, DEC-055).
 *
 * The Host-reviewed fixture is an INT UNSIGNED key declared as the UINT32 range, a signed INT key declared as the INT32
 * range, a BIGINT UNSIGNED key declared as its full range, and a deliberately wider BIGINT UNSIGNED key declared as
 * UINT32: a negative witness of an observed contradiction, not a normal use. The session counters are the server's own
 * aggregate counters, read by the test on the Host connection (test evidence only, never library SQL). Equal counters
 * for an outside lookup and an in-range absence of the same owner establish equal measured counts, not an exact SQL
 * trace; the exact statement ledger (one locking read, no UPDATE) is proved by the scripted unit witnesses.
 */
final class PdoBoundMatchedIntegerLookupIntegrationTest extends IntegrationTestCase
{
    private const UINT32_MAX = '4294967295';

    private PDO $observer;
    private string $narrow;
    private string $wide;
    private string $wider;
    private string $signed;
    /** @var list<string> */
    private array $created = [];
    /** @var list<PDO> */
    private array $owned = [];
    /** @var list<string> */
    private array $sessions = [];
    private bool $registered = true;

    protected function setUp(): void
    {
        $this->observer = $this->connect();
        $suffix = bin2hex(random_bytes(5));
        $this->narrow = 'it_lookup_n_' . $suffix;
        $this->wide = 'it_lookup_w_' . $suffix;
        $this->wider = 'it_lookup_x_' . $suffix;
        $this->signed = 'it_lookup_s_' . $suffix;
        foreach ([
            $this->narrow => ['INT UNSIGNED', "(0,7),(1,7),(4294967295,7)"],
            $this->wide => ['BIGINT UNSIGNED', "(0,7),(18446744073709551615,7)"],
            $this->wider => ['BIGINT UNSIGNED', "(1,7),(4294967296,7)"],
            $this->signed => ['INT', "(-2147483648,7),(-1,7),(2147483647,7)"],
        ] as $table => [$type, $rows]) {
            if ($this->observer->exec("CREATE TABLE `$table` (id $type NOT NULL PRIMARY KEY,v TINYINT NOT NULL) ENGINE=InnoDB") !== false) {
                $this->created[] = $table;
            }
            $this->observer->exec("INSERT INTO `$table` VALUES $rows");
        }
    }

    protected function tearDown(): void
    {
        try {
            while ($this->owned !== []) {
                array_pop($this->owned);
            }
            gc_collect_cycles();
            foreach ($this->created as $table) {
                $outcome = RootFixtureCleanup::dropWhenEnded($this->observer, $table, $this->sessions, $this->registered);
                if ($outcome !== RootFixtureCleanup::DROPPED) {
                    fwrite(STDERR, "Fixture {$table} {$outcome}; it is left for the disposable cleanup.\n");
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    /** @param class-string<PDO> $class */
    private function connection(string $class = PDO::class, bool $emulated = false, int $mode = PDO::ERRMODE_EXCEPTION, bool $strict = true, bool $buffered = true): PDO
    {
        $dsn = 'mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE') . ';charset=utf8mb4';
        $pdo = new $class($dsn, self::setting('USER'), self::setting('PASSWORD'), [PDO::ATTR_ERRMODE => $mode, PDO::ATTR_EMULATE_PREPARES => $emulated, Mysql::ATTR_MULTI_STATEMENTS => false, Mysql::ATTR_USE_BUFFERED_QUERY => $buffered]);
        $this->owned[] = $pdo;
        try {
            $this->sessions[] = RootFixtureCleanup::register($pdo);
        } catch (Throwable $failure) {
            $this->registered = false;

            throw $failure;
        }
        $pdo->exec($strict ? "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'" : "SET SESSION sql_mode = ''");

        return $pdo;
    }

    private function uint32(?string $table = null): Plan
    {
        return new Plan(self::setting('DATABASE'), $table ?? $this->narrow, ['id' => Domain::integer(0, self::UINT32_MAX)], ['v']);
    }

    private function uint64(): Plan
    {
        return new Plan(self::setting('DATABASE'), $this->wide, ['id' => Domain::integer(0, '18446744073709551615')], ['v']);
    }

    /** @return array<string, string> The v column of every row, keyed by its id. */
    private function rows(string $table): array
    {
        $statement = $this->observer->query("SELECT id, v FROM `$table` ORDER BY id");
        self::assertNotFalse($statement);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as $row) {
            self::assertIsArray($row);
            self::assertIsScalar($row[0]);
            self::assertIsScalar($row[1]);
            $rows[(string) $row[0]] = (string) $row[1];
        }
        self::assertTrue($statement->closeCursor());

        return $rows;
    }

    private function stored(string $table, int $id): string
    {
        return $this->scalar($this->observer, "SELECT v FROM `$table` WHERE id = $id");
    }

    /** @return array<string, int> The session's own statement counters (test evidence only). */
    private function counters(PDO $pdo): array
    {
        // Com_stmt_prepare is left out on purpose: with native prepares the server's own internal re-prepare accounting
        // of the same client prepare differs with the bound constant, while the client sends the same commands.
        $statement = $pdo->query("SHOW SESSION STATUS WHERE Variable_name IN ('Questions','Com_select','Com_update','Com_stmt_execute','Com_begin','Com_commit','Com_rollback')");
        self::assertNotFalse($statement);
        $counters = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as $row) {
            self::assertIsArray($row);
            self::assertIsString($row[0]);
            self::assertIsNumeric($row[1]);
            $counters[$row[0]] = (int) $row[1];
        }
        self::assertTrue($statement->closeCursor());
        ksort($counters);

        return $counters;
    }

    /** @return array<string, int> */
    private function delta(PDO $pdo, callable $call): array
    {
        $before = $this->counters($pdo);
        $call();
        $after = $this->counters($pdo);

        return array_map(static fn(string $name): int => $after[$name] - $before[$name], array_combine(array_keys($before), array_keys($before)));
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

    /** @return iterable<string, array{class-string<PDO>, bool, bool, int, bool}> */
    public static function profiles(): iterable
    {
        foreach ([PDO::class, Mysql::class] as $class) {
            foreach ([[false, true, PDO::ERRMODE_EXCEPTION], [true, false, PDO::ERRMODE_SILENT], [false, false, PDO::ERRMODE_WARNING], [true, true, PDO::ERRMODE_EXCEPTION]] as [$emulated, $buffered, $mode]) {
                foreach ([true, false] as $guarded) {
                    yield "$class-$emulated-$buffered-$mode-" . ($guarded ? 'guarded' : 'strict') => [$class, $emulated, $buffered, $mode, $guarded];
                }
            }
        }
    }

    /**
     * An outside value is measured with the same session counters as an ordinary in-range absence (statements, SELECT
     * and statement executions, START, ROLLBACK, no COMMIT) and Com_update stays zero. These are equal aggregate counts,
     * not an exact trace. An in-range positive control and an accepted unchanged write (a no-op) on the same owner and
     * connection still return true.
     *
     * @param class-string<PDO> $class
     */
    #[DataProvider('profiles')]
    public function testAnOutsideValueIsTheSameLockedReadAsAnInRangeAbsenceAndSettlesFalse(string $class, bool $emulated, bool $buffered, int $mode, bool $guarded): void
    {
        $pdo = $this->connection($class, $emulated, $mode, !$guarded, $buffered);
        $owner = $guarded ? Owner::guardedNonStrictIdentity($pdo) : Owner::strictIdentity($pdo);
        $before = $this->rows($this->narrow);

        // Warm-up: the connection's first measured call also counts one-time native preparation of the counter read.
        self::assertFalse($owner->newAttempt()->runByIntegerLookup($pdo, $this->uint32(), 3, ['v' => 9]));
        $this->counters($pdo);
        $result = null;
        $control = $this->delta($pdo, function () use ($owner, $pdo, &$result): void {
            $result = $owner->newAttempt()->runByIntegerLookup($pdo, $this->uint32(), 2, ['v' => 9]);
        });
        self::assertFalse($result, 'Control: an in-range absence.');
        self::assertSame(0, $control['Com_update']);
        self::assertGreaterThanOrEqual(1, $control['Com_select'] + $control['Com_stmt_execute'], 'Control: the measured Com_select plus Com_stmt_execute count is at least one (an aggregate count, not a trace).');

        foreach ([4294967296, '4294967296', -1, ['id' => '18446744073709551615'], '-9223372036854775808', PHP_INT_MAX] as $outside) {
            $attempt = $owner->newAttempt();
            $result = null;
            $delta = $this->delta($pdo, function () use ($attempt, $pdo, $outside, &$result): void {
                $result = $attempt->runByIntegerLookup($pdo, $this->uint32(), $outside, ['v' => 9]);
            });
            self::assertFalse($result);
            self::assertSame($control, $delta, 'The same measured session counters as the in-range absence, and Com_update zero.');
            $receipt = $attempt->settlement();
            self::assertSame([Effect::NoMatch, Transaction::RolledBack, Disposition::IdleConfirmed, null], [$receipt?->operationOutcome, $receipt?->transactionOutcome, $receipt?->disposition, $receipt?->failureStage]);
            self::assertFalse($pdo->inTransaction());
            self::assertFalse($owner->isStopped());
        }
        self::assertSame($before, $this->rows($this->narrow), 'No row was changed.');

        self::assertTrue($owner->newAttempt()->runByIntegerLookup($pdo, $this->uint32(), self::UINT32_MAX, ['v' => 8]), 'Positive control: the declared maximum is matched and written.');
        self::assertTrue($owner->newAttempt()->runByIntegerLookup($pdo, $this->uint32(), ['id' => 0], ['v' => 8]), 'Positive control: zero, through the one-column map.');
        $unchanged = $owner->newAttempt();
        self::assertTrue($unchanged->runByIntegerLookup($pdo, $this->uint32(), 1, ['v' => 7]), 'An accepted unchanged write (no-op) is a match.');
        self::assertSame(Effect::Committed, $unchanged->settlement()?->operationOutcome);
        self::assertSame(['0' => '8', '1' => '7', self::UINT32_MAX => '8'], $this->rows($this->narrow));
        self::assertSame($guarded ? '' : 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION', $this->scalar($pdo, 'SELECT @@SESSION.sql_mode'), 'No Host setting was changed.');
        self::assertSame($mode, $pdo->getAttribute(PDO::ATTR_ERRMODE));
    }

    /** The signed INT32 declaration: negative in-range values match exactly, values beyond either bound are absent. */
    public function testASignedDeclaredRangeMatchesItsNegativeBoundsAndOnlyItsOutsideIsAbsent(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $plan = new Plan(self::setting('DATABASE'), $this->signed, ['id' => Domain::integer('-2147483648', '2147483647')], ['v']);

        foreach ([[-1, 8, true], ['-2147483648', 8, true], [2147483647, 7, true], ['-2147483649', 9, false], [2147483648, 9, false], [-2, 9, false]] as [$id, $value, $expected]) {
            $attempt = $owner->newAttempt();
            self::assertSame($expected, $attempt->runByIntegerLookup($pdo, $plan, $id, ['v' => $value]), (string) $id);
            $receipt = $attempt->settlement();
            self::assertSame([$expected ? Effect::Committed : Effect::NoMatch, Disposition::IdleConfirmed, null], [$receipt?->operationOutcome, $receipt?->disposition, $receipt?->failureStage], (string) $id);
        }
        self::assertSame(['-2147483648' => '8', '-1' => '8', '2147483647' => '7'], $this->rows($this->signed), 'Only the in-range matches were written; the third is an accepted unchanged write.');
    }

    public function testTheFullBigintUnsignedRangeIsLosslessAndOnlyItsOutsideIsAbsent(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);

        self::assertTrue($owner->newAttempt()->runByIntegerLookup($pdo, $this->uint64(), '18446744073709551615', ['v' => 8]), 'The UINT64 maximum, bound as text, is matched exactly.');
        foreach ([-1, '-9223372036854775808'] as $outside) {
            $attempt = $owner->newAttempt();
            self::assertFalse($attempt->runByIntegerLookup($pdo, $this->uint64(), $outside, ['v' => 9]));
            self::assertSame(Effect::NoMatch, $attempt->settlement()?->operationOutcome);
        }
        self::assertSame(['0' => '7', '18446744073709551615' => '8'], $this->rows($this->wide));
    }

    /**
     * A wider column than declared holds a row the declaration says cannot exist. The locked read returns it; it is
     * refused before any UPDATE, as the library's own detection, and the owned window is rolled back.
     */
    public function testARowReturnedOutsideTheDeclaredRangeIsRefusedBeforeAnyUpdate(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $failure = null;
        $delta = $this->delta($pdo, function () use ($attempt, $pdo, &$failure): void {
            $failure = self::failure(fn() => $attempt->runByIntegerLookup($pdo, $this->uint32($this->wider), '4294967296', ['v' => 9]));
        });

        self::assertInstanceOf(MatchedMutationExecutionException::class, $failure);
        self::assertSame(Stage::Read, $failure->failureStage);
        self::assertSame(0, $delta['Com_update'], 'No UPDATE was sent.');
        $receipt = $attempt->settlement();
        self::assertSame([Effect::NoWrite, Transaction::RolledBack, Stage::Read], [$receipt?->operationOutcome, $receipt?->transactionOutcome, $receipt?->failureStage]);
        $evidence = $owner->failureOf($attempt, $failure);
        self::assertNotNull($evidence);
        self::assertSame([Source::LibraryDetected, Site::TargetReadValidation, null, null, false], [$evidence->source, $evidence->site, $evidence->sqlState, $evidence->driverCode, $evidence->verifiedTargetExecuteDuplicate]);
        self::assertSame(['1' => '7', '4294967296' => '7'], $this->rows($this->wider), 'The contradicting row was not written.');
        self::assertFalse($pdo->inTransaction());

        self::assertSame(Disposition::IdleConfirmed, $receipt?->disposition, 'The existing recovery confirmed the rollback and the idle end.');
        self::assertFalse($owner->isStopped(), 'A confirmed recovery leaves the connection reusable.');

        $identity = $owner->newAttempt();
        self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::failure(fn() => $identity->runByIdentity($pdo, $this->uint32($this->wider), '4294967296', ['v' => 9])), 'The default entry still refuses the outside value at admission.');
        self::assertSame(Disposition::NoAccess, $identity->settlement()?->disposition);
        self::assertTrue($owner->newAttempt()->runByIntegerLookup($pdo, $this->uint32($this->wider), 1, ['v' => 8]), 'The same connection still serves an in-range lookup.');
    }

    public function testInsideABasicScopeTheOutsideAbsenceIsOwnedAndSettledByItsOwnEnd(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $attempts = [];
        $results = $owner->scope(function (Owner $scope) use ($pdo, &$attempts): array {
            $results = [];
            foreach ([4294967296, 1] as $id) {
                $attempts[] = $attempt = $scope->newAttempt();
                $results[] = $attempt->runByIntegerLookup($pdo, $this->uint32(), $id, ['v' => 8]);
            }

            return $results;
        });

        self::assertSame([false, true], $results);
        self::assertSame([Effect::NoMatch, Transaction::RolledBack, Disposition::IdleConfirmed], [$attempts[0]->settlement()?->operationOutcome, $attempts[0]->settlement()?->transactionOutcome, $attempts[0]->settlement()?->disposition]);
        self::assertSame(Effect::Committed, $attempts[1]->settlement()?->operationOutcome);
        self::assertSame('8', $this->stored($this->narrow, 1));
        self::assertFalse($owner->isStopped());
    }

    public function testAsARootChildAndInASubordinateScopeTheOutsideAbsenceLeavesTheHostTransactionActive(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $root = $owner->newTransaction();
        /** @var list<array{Bound, bool, bool}> $children */
        $children = [];
        $root->run(function (Owner $context) use ($pdo, &$children): void {
            $child = $context->newAttempt();
            $children[] = [$child, $child->runByIntegerLookup($pdo, $this->uint32(), '4294967296', ['v' => 9]), $pdo->inTransaction()];
            $context->scope(function (Owner $scope) use ($pdo, &$children): void {
                $inner = $scope->newAttempt();
                $children[] = [$inner, $inner->runByIntegerLookup($pdo, $this->uint32(), -1, ['v' => 9]), $pdo->inTransaction()];
            });
            $last = $context->newAttempt();
            $children[] = [$last, $last->runByIntegerLookup($pdo, $this->uint32(), 1, ['v' => 8]), $pdo->inTransaction()];
            self::assertSame('7', $this->stored($this->narrow, 1), 'Nothing is committed while the root is open.');
        });

        self::assertSame([false, false, true], array_column($children, 1));
        self::assertSame([true, true, true], array_column($children, 2), 'The Host transaction stayed active after each child.');
        foreach ([0, 1] as $absent) {
            $receipt = $children[$absent][0]->settlement();
            self::assertSame([Effect::NoMatch, Transaction::HostActive, Disposition::HostActiveConfirmed], [$receipt?->operationOutcome, $receipt?->transactionOutcome, $receipt?->disposition]);
        }
        self::assertSame(Effect::PendingHost, $children[2][0]->settlement()?->operationOutcome);
        self::assertSame(Outcome::Committed, $root->transactionOutcome());
        self::assertSame('8', $this->stored($this->narrow, 1), 'The one root commit wrote only the in-range match.');
        self::assertFalse($pdo->inTransaction());
    }

    public function testBothEntriesShareOneInvocationOnARealConnection(): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        foreach ([['runByIdentity', 'runByIntegerLookup'], ['runByIntegerLookup', 'runByIdentity']] as [$first, $second]) {
            $attempt = $owner->newAttempt();
            self::assertFalse($attempt->{$first}($pdo, $this->uint32(), 2, ['v' => 9]));
            $receipt = $attempt->settlement();
            $delta = $this->delta($pdo, function () use ($attempt, $pdo, $second): void {
                self::assertInstanceOf(TransactionLifecycleException::class, self::failure(fn() => $attempt->{$second}($pdo, $this->uint32(), 1, ['v' => 8])));
            });
            self::assertSame(1, $delta['Questions'], 'The repeat sent nothing: only the counter read itself is counted.');
            self::assertSame($receipt, $attempt->settlement());
        }
        self::assertSame('7', $this->stored($this->narrow, 1));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function refusals(): iterable
    {
        yield 'text plan' => ['text', 'abc'];
        yield 'composite plan' => ['composite', ['id' => 1, 'other' => 1]];
        yield 'binary plan' => ['binary', 1];
        yield 'beyond the envelope' => ['uint32', '18446744073709551616'];
        yield 'padded text' => ['uint32', '01'];
        yield 'float' => ['uint32', 1.0];
    }

    #[DataProvider('refusals')]
    public function testIneligiblePlansAndValuesAreRefusedBeforeAnyStatement(string $kind, mixed $identity): void
    {
        $pdo = $this->connection();
        $owner = Owner::strictIdentity($pdo);
        $schema = self::setting('DATABASE');
        $plan = match ($kind) {
            'text' => new Plan($schema, $this->narrow, ['id' => Domain::text()], ['v']),
            'composite' => new Plan($schema, $this->narrow, ['id' => Domain::integer(0, 9), 'other' => Domain::integer(0, 9)], ['v']),
            'binary' => new Plan($schema, $this->narrow, ['id' => Domain::binary()], ['v']),
            default => $this->uint32(),
        };
        $attempt = $owner->newAttempt();
        $delta = $this->delta($pdo, function () use ($attempt, $pdo, $plan, $identity): void {
            // The identity is mixed at runtime so that a weak caller is refused, not coerced: reach it as such.
            self::assertInstanceOf(InvalidTransactionConfigurationException::class, self::failure(static fn() => (new \ReflectionMethod(Bound::class, 'runByIntegerLookup'))->invoke($attempt, $pdo, $plan, $identity, ['v' => 8])));
        });
        self::assertSame(1, $delta['Questions'], 'Refused before any statement.');
        self::assertSame(Disposition::NoAccess, $attempt->settlement()?->disposition);
        self::assertFalse($owner->isStopped());
    }
}
