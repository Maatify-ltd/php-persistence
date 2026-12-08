<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression\Examples;

use Closure;
use DomainException;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptCleanupStatusEnum as Cleanup;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptConnectionObservationEnum as Observation;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum as HostAction;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum as Operation;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum as Outcome;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionFunction;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__, 3) . '/examples/_bootstrap.php';

/**
 * SIMULATED evidence, not a native run: executes the real root blocks and the real cleanup tail of
 * examples/bound_matched_transaction_usage.php, extracted from the file, with test-owned duck-typed doubles for the
 * owner, the root and the PDOs. No example or runtime seam is added. The cleanup decision must follow the receipt of
 * the CURRENT root, and the exact first Throwable must never be replaced. Native behavior stays with the existing
 * integration tests and the disposable example smoke.
 */
final class BoundMatchedTransactionExampleLifecycleTest extends TestCase
{
    private const FINALLY = '} finally {';

    private static function source(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/examples/bound_matched_transaction_usage.php');
        self::assertIsString($source);

        return $source;
    }

    private static function receipt(
        Outcome $outcome = Outcome::RolledBack,
        Observation $observation = Observation::IdleObserved,
        HostAction $action = HostAction::None,
    ): TransactionAttemptSettlementDTO {
        return new TransactionAttemptSettlementDTO(
            Ownership::Owned,
            Operation::Unknown,
            $outcome,
            $observation,
            $action,
            null,
            Cleanup::NotNeeded,
            null,
            null,
            null,
            null,
            null,
        );
    }

    /**
     * Runs one real block of the example and then its real cleanup tail.
     *
     * @param array{0: string, 1: string} $markers Start and end text of the block inside the example file.
     * @param string $mode What the root double does when run: expected, twin, other or return.
     * @param string $mapping What failureOf answers for the Throwable it threw: mapped, null or foreign.
     * @param string|false|null $exec How the observer answers the DROP: acknowledged, false or a thrown fault.
     *
     * @return array{escaped: ?Throwable, tail: ?Throwable, calls: list<string>, thrown: ?Throwable}
     */
    private function execute(
        array $markers,
        string $mode,
        ?TransactionAttemptSettlementDTO $settlement,
        string $mapping = 'mapped',
        bool $stopped = false,
        string|false|null $exec = null,
        bool $creationFails = false,
    ): array {
        $source = self::source();
        $start = strpos($source, $markers[0]);
        $end = strpos($source, $markers[1]);
        $tail = strrpos($source, self::FINALLY);
        $close = strrpos($source, '}');
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        self::assertNotFalse($tail);
        self::assertNotFalse($close);
        $block = substr($source, $start, $end - $start);
        $finally = substr($source, $tail + strlen(self::FINALLY), $close - $tail - strlen(self::FINALLY));
        $header = substr($source, 0, (int) strpos($source, '$observer = php_persistence_example_connect();'));
        preg_match_all('/^use [^;]+;$/m', $header, $uses);

        $root = new class ($mode, $settlement, $mapping) {
            public ?Throwable $thrown = null;

            public function __construct(
                private readonly string $mode,
                private readonly ?TransactionAttemptSettlementDTO $settlement,
                private readonly string $mapping,
            ) {}

            public function run(Closure $work): bool
            {
                if ($this->mode === 'return') {
                    return true;
                }
                $known = (new ReflectionFunction($work))->getStaticVariables()['rejection'] ?? null;
                $this->thrown = match (true) {
                    $this->mode === 'expected' && $known instanceof Throwable => $known,
                    $this->mode === 'twin' => new DomainException('the unit of work is rejected'),
                    default => new RuntimeException('an unexpected failure'),
                };

                throw $this->thrown;
            }

            public function settlement(): ?TransactionAttemptSettlementDTO
            {
                return $this->settlement;
            }

            public function failureOf(Throwable $failure): ?TransactionAttemptSettlementDTO
            {
                if ($this->mapping === 'null' || $failure !== $this->thrown) {
                    return null;
                }

                return $this->mapping === 'foreign' ? new TransactionAttemptSettlementDTO(
                    Ownership::Owned,
                    Operation::Unknown,
                    Outcome::RolledBack,
                    Observation::IdleObserved,
                    HostAction::None,
                    null,
                    Cleanup::NotNeeded,
                    null,
                    null,
                    null,
                    null,
                    null,
                ) : $this->settlement;
            }
        };
        $thrown = static fn(): ?Throwable => $root->thrown;
        $owner = new class ($root, $stopped, $creationFails) {
            public function __construct(private readonly object $root, private readonly bool $stopped, private readonly bool $creationFails) {}

            public function newTransaction(): object
            {
                if ($this->creationFails) {
                    throw new RuntimeException('a root cannot be created');
                }

                return $this->root;
            }

            public function isStopped(): bool
            {
                return $this->stopped;
            }
        };
        $observer = new class extends PDO {
            /** @var list<string> */
            public array $calls = [];

            public string|false|null $answer = null;

            public function __construct() {}

            public function exec(string $statement): int|false
            {
                $this->calls[] = explode(' ', $statement, 2)[0];
                if ($this->answer === false) {
                    return false;
                }
                if ($this->answer !== null) {
                    throw new RuntimeException($this->answer);
                }

                return 0;
            }
        };
        $observer->answer = $exec;
        $pdo = new \stdClass();
        $scope = [
            'owner' => $owner,
            'observer' => $observer,
            'pdo' => $pdo,
            'plan' => new \stdClass(),
            'table' => 'owned_fixture',
            'created' => true,
            'failure' => null,
            'scalar' => static fn(): string => '',
            // Stale: the receipt of an earlier confirmed idle root, in scope when this block starts.
            'receipt' => self::receipt(Outcome::Committed),
        ];
        $code = implode("\n", $uses[0])
            . "\ntry {\n" . $block . "\n} catch (Throwable \$caught) {\n\$failure = \$caught;\n\$escaped = \$caught;\n}\n"
            . "try {\n" . $finally . "\n} catch (Throwable \$cleanupFailure) {\n\$tailFailure = \$cleanupFailure;\n}\n";
        $result = self::evaluate($code, $scope);

        return ['escaped' => $result['escaped'], 'tail' => $result['tailFailure'], 'calls' => $observer->calls, 'thrown' => $thrown()];
    }

    /**
     * Evaluates the extracted example code in a scope holding only the variables the example itself would have.
     *
     * @param array<string, mixed> $scope
     *
     * @return array{escaped: ?Throwable, tailFailure: ?Throwable}
     */
    private static function evaluate(string $code, array $scope): array
    {
        extract($scope);
        $escaped = null;
        $tailFailure = null;
        eval($code);

        return ['escaped' => $escaped, 'tailFailure' => $tailFailure];
    }

    /** @return array{0: string, 1: string} */
    private static function professional(): array
    {
        return ['    // Professional use:', "    php_persistence_example_assert(\$scalar(\$observer, \"SELECT v FROM \$table WHERE id=1\") === '8', 'The rolled back unit"];
    }

    /** @return array{0: string, 1: string} */
    private static function simple(): array
    {
        return ['    // Simple use:', '    php_persistence_example_assert($changed === true'];
    }

    public function testTheExactKnownRejectionWithItsOwnSettledReceiptIsConsumedAndCleanedUp(): void
    {
        $result = $this->execute(self::professional(), 'expected', self::receipt());

        self::assertNull($result['escaped']);
        self::assertNull($result['tail']);
        self::assertSame(['DROP'], $result['calls']);
    }

    /** @return iterable<string, array{string, ?TransactionAttemptSettlementDTO, string, bool, bool}> */
    public static function rethrown(): iterable
    {
        yield 'unexpected first with a settled receipt' => ['other', self::receipt(), 'mapped', false, true];
        yield 'same-type twin DomainException' => ['twin', self::receipt(), 'mapped', false, true];
        yield 'expected object, unconfirmed observation' => ['expected', self::receipt(Outcome::RolledBack, Observation::Unconfirmed), 'mapped', false, false];
        yield 'expected object, active observation' => ['expected', self::receipt(Outcome::RolledBack, Observation::ActiveObserved), 'mapped', false, false];
        yield 'expected object, host action required' => ['expected', self::receipt(Outcome::RolledBack, Observation::IdleObserved, HostAction::StopAndReconcileConnection), 'mapped', false, false];
        yield 'expected object, rollback not acknowledged' => ['expected', self::receipt(Outcome::Unknown), 'mapped', false, true];
        yield 'expected object, commit instead of rollback' => ['expected', self::receipt(Outcome::Committed), 'mapped', false, true];
        yield 'expected object, no receipt at all' => ['expected', null, 'mapped', false, false];
        yield 'expected object, failureOf gives null' => ['expected', self::receipt(), 'null', false, true];
        yield 'expected object, failureOf gives another receipt' => ['expected', self::receipt(), 'foreign', false, true];
        yield 'expected object, stopped owner' => ['expected', self::receipt(), 'mapped', true, false];
    }

    #[DataProvider('rethrown')]
    public function testAnythingElseRethrowsTheExactFirstThrowableAndOnlyItsOwnReceiptClearsCleanup(
        string $mode,
        ?TransactionAttemptSettlementDTO $settlement,
        string $mapping,
        bool $stopped,
        bool $drops,
    ): void {
        $result = $this->execute(self::professional(), $mode, $settlement, $mapping, $stopped);

        self::assertNotNull($result['thrown']);
        self::assertSame($result['thrown'], $result['escaped'], 'The exact first Throwable propagates, never an assertion about it.');
        self::assertNull($result['tail']);
        // The stale committed idle receipt of an earlier root is in scope in every case and never clears the DDL.
        self::assertSame($drops ? ['DROP'] : [], $result['calls']);
    }

    public function testAMissingRejectionOnNormalReturnFailsTheExampleWithoutInventingAFirstThrowable(): void
    {
        $result = $this->execute(self::professional(), 'return', self::receipt(Outcome::Committed));

        self::assertInstanceOf(RuntimeException::class, $result['escaped']);
        self::assertSame('The unit of work must be rejected', $result['escaped']->getMessage());
        self::assertNull($result['thrown']);
    }

    public function testAFailedDropNeverReplacesTheFirstThrowableButFailsAnOtherwiseGreenRun(): void
    {
        $withFirst = $this->execute(self::professional(), 'other', self::receipt(), 'mapped', false, false);
        self::assertNotNull($withFirst['thrown']);
        self::assertSame($withFirst['thrown'], $withFirst['escaped']);
        self::assertNull($withFirst['tail'], 'A secondary cleanup failure is reported, not thrown over the first.');
        self::assertSame(['DROP'], $withFirst['calls']);

        $thrownFirst = $this->execute(self::professional(), 'other', self::receipt(), 'mapped', false, 'drop fault');
        self::assertSame($thrownFirst['thrown'], $thrownFirst['escaped']);
        self::assertNull($thrownFirst['tail']);

        $green = $this->execute(self::professional(), 'expected', self::receipt(), 'mapped', false, false);
        self::assertNull($green['escaped']);
        self::assertInstanceOf(RuntimeException::class, $green['tail'], 'Success without acknowledged cleanup is not a successful example.');
        self::assertSame(['DROP'], $green['calls']);
    }

    /** @return iterable<string, array{?TransactionAttemptSettlementDTO, bool}> */
    public static function simpleEndings(): iterable
    {
        yield 'failure with an idle receipt of this root' => [self::receipt(Outcome::RolledBack), true];
        yield 'failure with an unconfirmed receipt of this root' => [self::receipt(Outcome::Unknown, Observation::Unconfirmed, HostAction::StopAndReconcileConnection), false];
        yield 'failure with no receipt of this root' => [null, false];
    }

    #[DataProvider('simpleEndings')]
    public function testTheSimpleRootReadsItsOwnReceiptAndRethrowsTheExactFirstThrowable(?TransactionAttemptSettlementDTO $settlement, bool $drops): void
    {
        $result = $this->execute(self::simple(), 'other', $settlement);

        self::assertNotNull($result['thrown']);
        self::assertSame($result['thrown'], $result['escaped']);
        self::assertSame($drops ? ['DROP'] : [], $result['calls']);
    }

    /** @return iterable<string, array{array{0: string, 1: string}}> */
    public static function blocks(): iterable
    {
        yield 'simple root' => [self::simple()];
        yield 'professional root' => [self::professional()];
    }

    /** @param array{0: string, 1: string} $markers */
    #[DataProvider('blocks')]
    public function testAStaleIdleReceiptNeverClearsCleanupWhenThisRootWasNeverCreated(array $markers): void
    {
        $result = $this->execute($markers, 'return', self::receipt(), creationFails: true);

        self::assertInstanceOf(RuntimeException::class, $result['escaped']);
        self::assertSame('a root cannot be created', $result['escaped']->getMessage());
        self::assertSame([], $result['calls'], 'The earlier root\'s idle receipt is not this root\'s proof.');
    }
}
