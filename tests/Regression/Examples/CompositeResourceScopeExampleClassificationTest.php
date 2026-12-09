<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression\Examples;

use Closure;
use DomainException;
use Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\MatchedMutationScriptedPdo;
use Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\RootFixtureCleanupObserver;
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

require_once dirname(__DIR__, 3) . '/examples/_bootstrap.php';

/**
 * SIMULATED evidence, not a native run (Lead R2 F143-06): executes the real expected-failure decision of
 * examples/composite_resource_scope_usage.php, namely its trusted `$lockCall`, its actual qualified release closure and its actual
 * catch block, all extracted from the file, with a scripted Host connection for the release statement and a duck-typed
 * owner double whose `failureOf()` answers with chosen evidence. The tracked attempt is a real issued attempt whose
 * terminal receipt is set in memory. The expected path is consumed only when every proven fact holds; otherwise the exact
 * escaping Throwable is rethrown unchanged and never replaced by an assertion or a release failure. The native run is the
 * example smoke.
 */
final class CompositeResourceScopeExampleClassificationTest extends TestCase
{
    private const EXAMPLE = __DIR__ . '/../../../examples/composite_resource_scope_usage.php';

    private static function source(): string
    {
        $source = file_get_contents(self::EXAMPLE);
        self::assertIsString($source);

        return $source;
    }

    /** The exact text between two markers of the example, excluding both. */
    private static function between(string $start, string $end): string
    {
        $source = self::source();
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

    /** A real attempt issued by a real owner, with its terminal receipt set in memory (it never runs here). */
    private static function attempt(Receipt $receipt): Attempt
    {
        $attempt = Owner::strictIdentity(new MatchedMutationScriptedPdo())->newAttempt();
        $set = Closure::bind(static function (Attempt $bound) use ($receipt): void {
            $bound->terminal = new MatchedMutationTerminalRecord($receipt, null);
        }, null, Attempt::class);
        $set($attempt);

        return $attempt;
    }

    /**
     * Runs the example's actual `$lockCall`, release closure (as the library would: at most once, a Throwable kept as
     * secondary only) and catch block, in one scope holding only the example's own variable names.
     *
     * @param array{acquired?: bool, receipt?: Receipt, evidence?: ?Evidence, stopped?: bool, cleanups?: int, escaped?: string} $facts
     * @param list<string|false|RuntimeException|array{mixed, bool|RuntimeException}> $releaseReads
     *
     * @return array{rethrown: ?Throwable, primary: Throwable, releases: int, released: bool, secondaries: list<Throwable>, trace: list<string>}
     */
    private static function decide(array $facts, array $releaseReads = ['1']): array
    {
        $lockCall = self::between('$lockCall = ', "};\n") . '}';
        $cleanup = self::between('$scope->stopAfterCompositeFailure($primary, ', ");\n\n                throw \$primary;");
        $catch = self::between("        php_persistence_example_assert(false, 'The rejected operation must fail');\n", "    unset(\$escaped);");

        $primary = new DomainException('Duplicate entry for key uq');
        $receipt = $facts['receipt'] ?? self::receipt();
        $track = new class {
            public bool $acquired = false;
            public ?Attempt $attempt = null;
            public ?Throwable $first = null;
            public int $releases = 0;
            public bool $released = false;
        };
        $track->acquired = $facts['acquired'] ?? true;
        $track->attempt = self::attempt($receipt);
        $track->first = ($facts['escaped'] ?? 'first') === 'none' ? null : $primary;
        $evidence = array_key_exists('evidence', $facts) ? $facts['evidence'] : self::evidence($receipt);
        $owner = new class ($track->attempt, $track->first, $evidence, $facts['stopped'] ?? true) {
            public function __construct(private readonly Attempt $attempt, private readonly ?Throwable $first, private readonly ?Evidence $evidence, private readonly bool $stopped) {}

            public function failureOf(object $attempt, Throwable $failure): ?Evidence
            {
                return $attempt === $this->attempt && $failure === $this->first ? $this->evidence : null;
            }

            public function isStopped(): bool
            {
                return $this->stopped;
            }
        };
        $pdo = new RootFixtureCleanupObserver($releaseReads);
        $input = match ($facts['escaped'] ?? 'first') {
            'first' => $primary,
            'twin' => new DomainException('Duplicate entry for key uq'),
            default => new RuntimeException('The rejected operation must fail'),
        };
        $lock = 'example_lock';
        $secondaries = [];
        $rethrown = null;
        $code = "\$lockCall = $lockCall;\n\$release = $cleanup;\n"
            . "for (\$run = 0; \$run < \$cleanups; ++\$run) { try { \$release(); } catch (Throwable \$secondary) { \$secondaries[] = \$secondary; } }\n"
            . "try {\n    throw \$input;\n" . $catch . "\n";
        $cleanups = $facts['cleanups'] ?? 1;
        try {
            eval($code);
        } catch (Throwable $out) {
            $rethrown = $out;
        }

        return ['rethrown' => $rethrown, 'primary' => $input, 'releases' => $track->releases, 'released' => $track->released, 'secondaries' => $secondaries, 'trace' => $pdo->trace];
    }

    public function testTheProvenDuplicateWithOneCompletedAffirmativeReleaseIsTheOnlyConsumedPath(): void
    {
        $result = self::decide([]);

        self::assertNull($result['rethrown'], 'Every proven fact holds: the expected failure is consumed.');
        self::assertSame(['query', 'close'], $result['trace'], 'One release statement with its cursor closed.');
        self::assertSame(1, $result['releases']);
        self::assertTrue($result['released']);
    }

    /** @return iterable<string, array{array{acquired?: bool, receipt?: Receipt, evidence?: ?Evidence, stopped?: bool, cleanups?: int, escaped?: string}, list<string|false|RuntimeException|array{mixed, bool|RuntimeException}>}> */
    public static function rethrown(): iterable
    {
        $receipt = self::receipt();
        yield 'release freed the lock but its cursor close failed' => [[], [['1', false]]];
        yield 'release not affirmative' => [[], ['0']];
        yield 'release not acknowledged' => [[], [false]];
        yield 'release threw' => [[], [new RuntimeException('server gone')]];
        yield 'not the verified duplicate (E1 false)' => [['receipt' => $receipt, 'evidence' => self::evidence($receipt, false)], ['1']];
        yield 'evidence of another receipt' => [['evidence' => self::evidence(self::receipt())], ['1']];
        yield 'failureOf maps nothing' => [['evidence' => null], ['1']];
        yield 'rollback not confirmed' => [['receipt' => $unknown = self::receipt(Disposition::IdleConfirmed, Transaction::Unknown), 'evidence' => self::evidence($unknown)], ['1']];
        yield 'not an idle end' => [['receipt' => $discard = self::receipt(Disposition::DiscardRequired), 'evidence' => self::evidence($discard)], ['1']];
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
    #[DataProvider('rethrown')]
    public function testAnyUnprovenFactRethrowsTheExactEscapingThrowableUnchanged(array $facts, array $reads): void
    {
        $result = self::decide($facts, $reads);

        self::assertSame($result['primary'], $result['rethrown'], 'The exact escaping Throwable, never an assertion or a release failure.');
        foreach ($result['secondaries'] as $secondary) {
            self::assertNotSame($secondary, $result['rethrown'], 'A failed release stays secondary.');
        }
    }

    public function testTheSuccessLineFollowsTheVerifiedTeardown(): void
    {
        $source = self::source();
        $success = strrpos($source, 'echo "Resource scopes:');
        self::assertNotFalse($success);
        self::assertGreaterThan(strrpos($source, '} finally {'), $success, 'Printed only after the finally block that verifies the teardown.');
        self::assertSame(1, substr_count($source, 'echo '));
    }
}
