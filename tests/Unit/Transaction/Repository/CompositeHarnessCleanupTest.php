<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Closure;
use DomainException;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO as Evidence;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO as Receipt;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationTerminalRecord;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt as Attempt;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Executes the shipped shared fixture teardown of the installed consumer scenarios (harness/fixture-session-cleanup.php,
 * loaded from the file, not copied) and the real trailing finally / exit / success block of the composite resource
 * scope harness, with a scripted observer and no database. SIMULATED evidence: it proves the reads, cursor releases and
 * DDL attempts of the real cleanup code and the script's exit status, not a real server session lifecycle; the native
 * run is the installed consumer verification.
 */
final class CompositeHarnessCleanupTest extends TestCase
{
    private const SHARED = __DIR__ . '/../../../../harness/fixture-session-cleanup.php';
    private const HARNESS = __DIR__ . '/../../../../harness/composite-resource-scope-api.php';

    public static function setUpBeforeClass(): void
    {
        require_once self::SHARED;
    }

    /** Calls one of the shipped shared functions by name. */
    private static function shipped(string $function, mixed ...$arguments): mixed
    {
        self::assertTrue(is_callable($function));

        return call_user_func_array($function, $arguments);
    }

    /** @param list<string> $sessions */
    private static function cleanup(RootFixtureCleanupObserver $observer, array $sessions, bool $created = true, bool $completed = true): string
    {
        $outcome = self::shipped('fixtureCleanup', $observer, 't', $sessions, $created, $completed);
        self::assertIsString($outcome);

        return $outcome;
    }

    public function testACompletedRunWithEveryHostSessionEndedIsDroppedAfterAcknowledgedReads(): void
    {
        $observer = new RootFixtureCleanupObserver(['0', '0']);

        self::assertSame('dropped', self::cleanup($observer, ['11', '12']));
        self::assertSame(['query', 'close', 'query', 'close', 'ddl'], $observer->trace);
        self::assertSame(['SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = 11', 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = 12'], $observer->queries);
    }

    public function testAFailedRunAnUnownedFixtureOrNoRegisteredSessionSendsNothing(): void
    {
        foreach ([[['11'], true, false], [['11'], false, true], [[], true, true]] as [$sessions, $created, $completed]) {
            $observer = new RootFixtureCleanupObserver(['0']);
            self::assertNotSame('dropped', self::cleanup($observer, $sessions, $created, $completed));
            self::assertSame([], $observer->trace, 'No session read and no DDL.');
        }
    }

    /** @return iterable<string, array{list<string|false|RuntimeException|array{mixed, bool|RuntimeException}>, list<string>}> */
    public static function unproven(): iterable
    {
        yield 'second session still live' => [['0', ...array_fill(0, 30, '1')], ['11', '12']];
        yield 'observation fails' => [[false], ['11']];
        yield 'observation throws' => [[new RuntimeException('observer gone')], ['11']];
        yield 'zero but cursor release fails' => [[['0', false]], ['11']];
        yield 'non-canonical count' => [['00'], ['11']];
        yield 'non-numeric count' => [['none'], ['11']];
        yield 'invalid registered session' => [['0'], ['011']];
    }

    /**
     * @param list<string|false|RuntimeException|array{mixed, bool|RuntimeException}> $reads
     * @param list<string> $sessions
     */
    #[DataProvider('unproven')]
    public function testAnUnprovenSessionEndSendsNoDdlAndNeverThrows(array $reads, array $sessions): void
    {
        $observer = new RootFixtureCleanupObserver($reads);

        self::assertNotSame('dropped', self::cleanup($observer, $sessions));
        self::assertNotContains('ddl', $observer->trace);
    }

    public function testAnUnacknowledgedOrThrowingDropIsReportedWithoutThrowing(): void
    {
        $observer = new RootFixtureCleanupObserver(['0']);
        $observer->ddlResult = false;
        self::assertSame('the DROP was not acknowledged', self::cleanup($observer, ['11']));

        $observer = new RootFixtureCleanupObserver(['0']);
        $observer->ddlFault = new RuntimeException('drop failed');
        self::assertSame('the cleanup failed', self::cleanup($observer, ['11']));
    }

    public function testTheSessionIdentityIsValidatedWhenItIsRegistered(): void
    {
        self::assertSame('42', self::shipped('fixtureSessionId', new RootFixtureCleanupObserver(['42'])));
        foreach (['0', '007', 'x', ['42', false]] as $read) {
            try {
                self::shipped('fixtureSessionId', new RootFixtureCleanupObserver([$read]));
                self::fail('A non-canonical or unacknowledged session identity is refused at registration.');
            } catch (RuntimeException) {
            }
        }
    }

    /**
     * Runs the harness's real trailing block in a subprocess.
     *
     * @return array{int, string, string, string} exit status, stdout, stderr, observer trace
     */
    private function script(string $setup, bool $primary): array
    {
        $source = (string) file_get_contents(self::HARNESS);
        $tail = substr($source, (int) strrpos($source, '} finally {'));
        $script = "<?php\ndeclare(strict_types=1);\nrequire " . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ";\n"
            . 'require ' . var_export(realpath(self::SHARED), true) . ";\n"
            . "\$pdo = new stdClass(); \$pro = new stdClass(); \$table = 'consumer_scope_probe'; \$sessions = ['11', '12']; \$created = true; \$completed = false;\n"
            . "\$observer = new Maatify\\PhpPersistence\\Tests\\Unit\\Transaction\\Repository\\RootFixtureCleanupObserver([]);\n"
            . $setup . "\n"
            . "register_shutdown_function(static function () use (\$observer): void { fwrite(STDOUT, 'TRACE=' . implode(',', \$observer->trace) . \"\\n\"); });\n"
            . "try {\n" . ($primary ? "    throw new DomainException('the first failure');\n" : '') . $tail;
        $file = tempnam(sys_get_temp_dir(), 'scopeexit');
        self::assertIsString($file);
        file_put_contents($file, $script);
        $process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $status = proc_close($process);
        unlink($file);
        $trace = [];
        preg_match('/^TRACE=(.*)$/m', $out, $trace);

        return [$status, $out, $err, $trace[1] ?? '?'];
    }

    public function testTheHarnessPrintsSuccessAndExitsZeroOnlyAfterAVerifiedDrop(): void
    {
        [$status, $out, , $trace] = $this->script('$completed = true; $observer->setReads([\'0\', \'0\']);', false);

        self::assertSame(0, $status);
        self::assertStringContainsString('Consumer resource scope API verified.', $out);
        self::assertSame('query,close,query,close,ddl', $trace);
    }

    public function testAnUnprovenCleanupExitsNonzeroWithoutSuccessOrDdl(): void
    {
        [$status, $out, $err, $trace] = $this->script('$completed = true; $observer->setReads([\'0\', ...array_fill(0, 30, \'1\')]);', false);

        self::assertSame(1, $status);
        self::assertStringNotContainsString('Consumer resource scope API verified.', $out);
        self::assertStringContainsString('left in place', $err);
        self::assertStringNotContainsString('ddl', $trace);
    }

    public function testAFailedBodyKeepsItsFirstFailureAndSendsNothing(): void
    {
        [$status, $out, $err, $trace] = $this->script('$observer->setReads([\'0\', \'0\']); $observer->ddlFault = new RuntimeException(\'cleanup ddl failed\');', true);

        self::assertSame(255, $status, 'The uncaught first failure ends the script.');
        self::assertStringContainsString('DomainException: the first failure', $out . $err);
        self::assertStringNotContainsString('cleanup ddl failed', $out . $err);
        self::assertStringNotContainsString('Consumer resource scope API verified.', $out);
        self::assertSame('', $trace, 'A failed run reads no session and sends no DDL.');
    }

    public function testTheHarnessRegistersEachSessionBeforeWorkThroughTheStrictIdentityRead(): void
    {
        $source = (string) file_get_contents(self::HARNESS);
        self::assertSame(2, substr_count($source, '$sessions[] = fixtureSessionId('), 'Both Host sessions are registered through the strict identity read.');
        self::assertStringNotContainsString("scopeValue(\$pdo, 'SELECT CONNECTION_ID()')", $source);
        self::assertStringNotContainsString('function scopeSessionEnded', $source, 'No second session-end helper.');
    }

    /** The exact text between two markers of the harness, excluding both. */
    private static function between(string $start, string $end): string
    {
        $source = (string) file_get_contents(self::HARNESS);
        $from = strpos($source, $start);
        self::assertNotFalse($from, $start);
        $from += strlen($start);
        $to = strpos($source, $end, $from);
        self::assertNotFalse($to, $end);

        return substr($source, $from, $to - $from);
    }

    private static function receipt(Disposition $disposition = Disposition::IdleConfirmed, Transaction $transaction = Transaction::RolledBack): Receipt
    {
        return new Receipt(Effect::NotRun, $transaction, $disposition, Stage::Update, '23000', 1062);
    }

    private static function evidence(Receipt $receipt, bool $duplicate = true): Evidence
    {
        return new Evidence(Source::ExternalCallThrew, Site::TargetUpdateExecute, PDO::ERRMODE_EXCEPTION, '23000', 1062, $duplicate, $receipt);
    }

    /**
     * Runs the harness's actual trusted `scopeLock`, its actual qualified release closure (at most once per run, a
     * Throwable kept as secondary as the library does) and its actual catch block, with a scripted Host connection for
     * the release statement, a real issued attempt whose receipt is set in memory and a duck-typed owner double.
     *
     * @param array{acquired?: bool, receipt?: Receipt, evidence?: ?Evidence, stopped?: bool, cleanups?: int, escaped?: string} $facts
     * @param list<string|false|RuntimeException|array{mixed, bool|RuntimeException}> $releaseReads
     *
     * @return array{rethrown: ?Throwable, primary: Throwable, trace: list<string>}
     */
    private static function decide(array $facts, array $releaseReads = ['1']): array
    {
        if (!function_exists('scopeLock')) {
            eval('function scopeLock(PDO $raw, string $sql): void' . "\n" . self::between("function scopeLock(PDO \$raw, string \$sql): void\n", "\n}\n") . "\n}\n");
        }
        $cleanup = self::between('$context->stopAfterCompositeFailure($primary, ', ");\n\n                throw \$primary;");
        $catch = self::between("        scopeAssert(false, 'The primary must escape');\n", "    scopeAssert(\$lockFree(), 'The qualified cleanup released the lock');");

        $primary = new DomainException('Duplicate entry for key uq');
        $receipt = $facts['receipt'] ?? self::receipt();
        $failed = Owner::strictIdentity(new MatchedMutationScriptedPdo())->newAttempt();
        $set = Closure::bind(static function (Attempt $bound) use ($receipt): void {
            $bound->terminal = new MatchedMutationTerminalRecord($receipt, null);
        }, null, Attempt::class);
        $set($failed);
        $first = ($facts['escaped'] ?? 'first') === 'none' ? null : $primary;
        $evidence = array_key_exists('evidence', $facts) ? $facts['evidence'] : self::evidence($receipt);
        $owner = new class ($failed, $first, $evidence, $facts['stopped'] ?? true) {
            public function __construct(private readonly object $attempt, private readonly ?Throwable $first, private readonly ?Evidence $evidence, private readonly bool $stopped) {}

            public function failureOf(object $attempt, Throwable $failure): ?Evidence
            {
                return $attempt === $this->attempt && $failure === $this->first ? $this->evidence : null;
            }

            public function isStopped(): bool
            {
                return $this->stopped;
            }
        };
        $input = match ($facts['escaped'] ?? 'first') {
            'first' => $primary,
            'twin' => new DomainException('Duplicate entry for key uq'),
            default => new RuntimeException('The primary must escape'),
        };
        $pdo = new RootFixtureCleanupObserver($releaseReads);
        $lock = 'consumer_lock';
        $acquired = $facts['acquired'] ?? true;
        $calls = 0;
        $released = false;
        $runs = $facts['cleanups'] ?? 1;
        $rethrown = null;
        try {
            eval("\$release = $cleanup;\nfor (\$run = 0; \$run < \$runs; ++\$run) { try { \$release(); } catch (Throwable) { } }\ntry {\n    throw \$input;\n" . $catch . "\n");
        } catch (Throwable $out) {
            $rethrown = $out;
        }

        return ['rethrown' => $rethrown, 'primary' => $input, 'trace' => $pdo->trace];
    }

    public function testTheHarnessConsumesOnlyTheProvenDuplicateWithOneCompletedAffirmativeRelease(): void
    {
        $result = self::decide([]);

        self::assertNull($result['rethrown']);
        self::assertSame(['query', 'close'], $result['trace']);
    }

    /** @return iterable<string, array{array{acquired?: bool, receipt?: Receipt, evidence?: ?Evidence, stopped?: bool, cleanups?: int, escaped?: string}, list<string|false|RuntimeException|array{mixed, bool|RuntimeException}>}> */
    public static function harnessRethrown(): iterable
    {
        $receipt = self::receipt();
        yield 'release freed the lock but its cursor close failed' => [[], [['1', false]]];
        yield 'release not affirmative' => [[], ['0']];
        yield 'release threw' => [[], [new RuntimeException('server gone')]];
        yield 'not the verified duplicate (E1 false)' => [['receipt' => $receipt, 'evidence' => self::evidence($receipt, false)], ['1']];
        yield 'evidence of another receipt' => [['evidence' => self::evidence(self::receipt())], ['1']];
        yield 'rollback not confirmed' => [['receipt' => $unknown = self::receipt(Disposition::IdleConfirmed, Transaction::Unknown), 'evidence' => self::evidence($unknown)], ['1']];
        yield 'owner not stopped' => [['stopped' => false], ['1']];
        yield 'acquisition not affirmative' => [['acquired' => false], ['1']];
        yield 'release never ran' => [['cleanups' => 0], []];
        yield 'release ran twice' => [['cleanups' => 2], ['1', '1']];
        yield 'a same-type twin escaped' => [['escaped' => 'twin'], ['1']];
        yield 'no primary: the success assertion escaped' => [['escaped' => 'none'], ['1']];
    }

    /**
     * @param array{acquired?: bool, receipt?: Receipt, evidence?: ?Evidence, stopped?: bool, cleanups?: int, escaped?: string} $facts
     * @param list<string|false|RuntimeException|array{mixed, bool|RuntimeException}> $reads
     */
    #[DataProvider('harnessRethrown')]
    public function testTheHarnessRethrowsTheExactEscapingThrowableForAnyUnprovenFact(array $facts, array $reads): void
    {
        $result = self::decide($facts, $reads);

        self::assertSame($result['primary'], $result['rethrown']);
    }
}
