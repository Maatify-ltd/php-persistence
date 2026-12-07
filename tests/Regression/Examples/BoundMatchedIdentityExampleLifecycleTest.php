<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression\Examples;

use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use PDO;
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
