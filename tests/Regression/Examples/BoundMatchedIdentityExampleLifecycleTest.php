<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression\Examples;

use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__, 3) . '/examples/_bootstrap.php';

/**
 * Executes the bound example's own failure-path code with test-owned doubles; adds no example or runtime seam.
 * The cleanup decision must follow the receipt of the failed operation, never a receipt of an earlier one.
 */
final class BoundMatchedIdentityExampleLifecycleTest extends TestCase
{
    private static function source(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/examples/bound_matched_identity_usage.php');
        self::assertIsString($source);

        return $source;
    }

    private static function receipt(Disposition $disposition): MatchedMutationSettlementDTO
    {
        return new MatchedMutationSettlementDTO(Effect::Unknown, Transaction::Unknown, $disposition, null, null, null);
    }

    /** @return iterable<string, array{?Throwable, ?Disposition, bool}> In-flight failure, last receipt and whether DDL may run. */
    public static function endings(): iterable
    {
        yield 'no failure in flight' => [null, null, true];
        yield 'failure with a confirmed idle receipt' => [new RuntimeException('first'), Disposition::IdleConfirmed, true];
        yield 'failure with a discard receipt' => [new RuntimeException('first'), Disposition::DiscardRequired, false];
        yield 'failure with no receipt of its own' => [new RuntimeException('first'), null, false];
    }

    #[DataProvider('endings')]
    public function testCleanupFollowsOnlyTheLastReceiptAndNeverBlindDdl(?Throwable $failure, ?Disposition $last, bool $drops): void
    {
        $source = self::source();
        $boundary = '} finally {';
        $start = strrpos($source, $boundary);
        $end = strrpos($source, '}');
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        $code = substr($source, $start + strlen($boundary), $end - $start - strlen($boundary));

        $observer = new class extends PDO {
            /** @var list<string> */
            public array $calls = [];

            public function __construct() {}

            public function exec(string $statement): int
            {
                $this->calls[] = explode(' ', $statement, 2)[0];

                return 0;
            }
        };
        $receipt = $last === null ? null : self::receipt($last);
        $created = true;
        $table = 'owned_fixture';
        $pdo = new class extends PDO {
            public function __construct() {}
        };
        eval($this->prepared($code));

        self::assertSame($drops ? ['DROP'] : [], $observer->calls);
    }

    private function prepared(string $code): string
    {
        // The example imports the enum with a file-level alias; the evaluated tail needs the same name in scope.
        return 'use ' . Disposition::class . ' as Disposition;' . "\n" . $code;
    }

    /**
     * Executes the example's own duplicate-key block and then its own cleanup tail, extracted from the file, with
     * duck-typed doubles for the owner and the attempt (the example declares no types). A stale idle receipt of an
     * earlier operation is in scope when the duplicate attempt starts.
     *
     * @return array{?Throwable, list<string>, PDOException}
     */
    private function runDuplicateBlock(Disposition $receipt, string $evidenceKind, bool $stopped = false): array
    {
        $source = self::source();
        $start = strpos($source, '    // A duplicate key: catch the first Throwable');
        $end = strpos($source, "    php_persistence_example_assert(!\$owner->isStopped(), 'The rolled back duplicate");
        $tail = strrpos($source, '} finally {');
        $close = strrpos($source, '}');
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        self::assertNotFalse($tail);
        self::assertNotFalse($close);
        $block = substr($source, $start, $end - $start);
        $finally = substr($source, $tail + strlen('} finally {'), $close - $tail - strlen('} finally {'));
        preg_match_all('/^use [^;]+;$/m', substr($source, 0, strpos($source, '$observer = php_persistence_example_connect();') ?: 0), $uses);

        $injectedFirst = new PDOException('duplicate'); // Never named in the evaluated example code.
        $injectedFirst->errorInfo = ['23000', 1062, 'Duplicate entry'];
        $settlement = new MatchedMutationSettlementDTO(Effect::Unknown, Transaction::Unknown, $receipt, null, null, null);
        $verified = $evidenceKind === 'verified';
        $evidence = $evidenceKind === 'null' ? null : new MatchedMutationFailureEvidenceDTO(
            Source::ExternalCallThrew,
            Site::TargetUpdateExecute,
            PDO::ERRMODE_EXCEPTION,
            $verified ? '23000' : null,
            $verified ? 1062 : null,
            $verified,
            $settlement,
        );
        $duplicateDouble = new class ($injectedFirst, $settlement) {
            public function __construct(private readonly Throwable $first, private readonly MatchedMutationSettlementDTO $settlement) {}

            public function runByIdentity(mixed ...$arguments): bool
            {
                throw $this->first;
            }

            public function settlement(): MatchedMutationSettlementDTO
            {
                return $this->settlement;
            }
        };
        $owner = new class ($evidence, $stopped, $duplicateDouble) {
            public function __construct(
                private readonly ?MatchedMutationFailureEvidenceDTO $evidence,
                private readonly bool $stopped,
                private readonly object $duplicate,
            ) {}

            public function newAttempt(): object
            {
                return $this->duplicate;
            }

            public function failureOf(object $attempt, Throwable $failure): ?MatchedMutationFailureEvidenceDTO
            {
                return $this->evidence;
            }

            public function isStopped(): bool
            {
                return $this->stopped;
            }
        };
        $observer = new class extends PDO {
            /** @var list<string> */
            public array $calls = [];

            public function __construct() {}

            public function exec(string $statement): int
            {
                $this->calls[] = explode(' ', $statement, 2)[0];

                return 0;
            }
        };
        $pdo = new class extends PDO {
            public function __construct() {}
        };
        $plan = new \stdClass();
        $table = 'owned_fixture';
        $created = true;
        $failure = null;
        $receipt = self::receipt(Disposition::IdleConfirmed); // Stale: the receipt of an earlier confirmed idle operation.
        $escaped = null;
        $code = implode("\n", $uses[0]) . "\ntry {\n" . $block . "\n} catch (Throwable \$caught) {\n\$failure = \$caught;\n\$escaped = \$caught;\n}\n" . $finally;
        eval($code);

        return [$escaped, $observer->calls, $injectedFirst];
    }

    /** @return iterable<string, array{Disposition, string, bool}> Receipt of the duplicate attempt, evidence kind (verified, unverified, null), whether DDL is allowed. */
    public static function duplicateEndings(): iterable
    {
        yield 'verified duplicate but discard required' => [Disposition::DiscardRequired, 'verified', false];
        yield 'unverified evidence and discard required' => [Disposition::DiscardRequired, 'unverified', false];
        yield 'no evidence at all and discard required' => [Disposition::DiscardRequired, 'null', false];
        yield 'unverified evidence on a confirmed idle session' => [Disposition::IdleConfirmed, 'unverified', true];
        yield 'no evidence at all on a confirmed idle session' => [Disposition::IdleConfirmed, 'null', true];
    }

    #[DataProvider('duplicateEndings')]
    public function testTheDuplicateBlockRethrowsTheSameThrowableAndTheStaleIdleReceiptNeverClearsDdl(Disposition $receipt, string $evidenceKind, bool $drops): void
    {
        [$escaped, $calls, $injected] = $this->runDuplicateBlock($receipt, $evidenceKind);

        self::assertSame($injected, $escaped, 'The exact first Throwable propagates, never an assertion about it.');
        self::assertSame($drops ? ['DROP'] : [], $calls);
    }

    public function testEveryOperationBindsItsOwnReceiptBeforeAnythingIsClassified(): void
    {
        $source = self::source();

        // Each attempt starts from a null receipt; the duplicate attempt's receipt is read on every return or throw,
        // before the first Throwable is classified, and an unsettled end rethrows that exact Throwable.
        self::assertSame(2, preg_match_all('/\$receipt = null;[^\n]*\n(?:\s*\/\/[^\n]*\n)?\s*\$(?:attempt|duplicate) = \$owner->newAttempt\(\);/', $source));
        $read = strpos($source, '$receipt = $duplicate->settlement();');
        $classify = strpos($source, '$owner->failureOf($duplicate, $first)');
        $rethrow = strpos($source, "\$receipt?->disposition !== Disposition::IdleConfirmed");
        self::assertIsInt($read);
        self::assertIsInt($classify);
        self::assertIsInt($rethrow);
        self::assertLessThan($classify, $read);
        self::assertLessThan(strpos($source, 'throw $first;', $rethrow), $rethrow);
        self::assertStringNotContainsString('$receipt = $evidence->settlement', $source, 'A verified flag is never a receipt.');
    }
}
