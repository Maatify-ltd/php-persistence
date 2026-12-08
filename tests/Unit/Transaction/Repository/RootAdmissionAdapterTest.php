<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Closure;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum as HostAction;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum as Outcome;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationAdmissionRecord;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationDriver;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationFailureRecorder;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationRootSeam;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationTransaction;
use Maatify\PhpPersistence\Transaction\Repository\TransactionAttemptConnection;
use Maatify\PhpPersistence\Transaction\Repository\TransactionAttemptExecution;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use SensitiveParameterValue;
use Throwable;

/**
 * The production root admission adapter (#132 S1-U3, F142-04) driven through the engine with a scripted driver, for
 * the faults that have no deterministic native timing (activity drift, authority lost during capture). Simulated
 * evidence: the exact-native class check is decided by one boolean the adapter receives, so no public bypass exists.
 * The closure below mirrors the one the facade builds; its production body is the adapter under test.
 */
final class RootAdmissionAdapterTest extends TestCase
{
    /** @return array{?Throwable, TransactionAttemptSettlementDTO, bool, ?string} */
    private static function admission(MatchedMutationScriptedPdo $pdo, ?Closure $gate = null): array
    {
        $open = true;
        $gate ??= static function () use (&$open): bool {
            return $open;
        };
        $record = new MatchedMutationAdmissionRecord();
        $admit = Closure::bind(
            static fn(bool $exact, Closure $read, Closure $mode, MatchedMutationDriver $driver, Closure $gate, bool $guarded, MatchedMutationFailureRecorder $recorder, MatchedMutationAdmissionRecord $record): ?string => self::admit($exact, $read, $mode, $driver, $gate, $guarded, $recorder, $record),
            null,
            PdoBoundMatchedMutationTransaction::class,
        );
        $session = null;
        $seam = new MatchedMutationRootSeam(
            static function () use ($pdo, $gate, $admit, $record, &$session): ?string {
                $recorder = new MatchedMutationFailureRecorder();

                return $session = $admit(
                    true,
                    MatchedMutationDriver::attributeReader($pdo, $gate, $recorder),
                    static fn(): mixed => $pdo->getAttribute(PDO::ATTR_ERRMODE),
                    new MatchedMutationDriver($pdo, $gate, $recorder),
                    $gate,
                    false,
                    $recorder,
                    $record,
                );
            },
            static fn(): bool => true,
            static function (): void {},
            $gate,
            static fn(): ?Throwable => null,
            static fn(bool $clean): bool => true,
            static function (?Throwable $failure): void {},
            static fn(Throwable $failure): array => $record->factsOf($failure),
        );
        $execution = new TransactionAttemptExecution();
        $execution->claim();
        $ran = false;
        $thrown = null;
        try {
            $execution->root(new TransactionAttemptConnection($pdo, $gate), static function () use (&$ran): void {
                $ran = true;
            }, $seam);
        } catch (Throwable $caught) {
            $thrown = $caught;
        }
        $receipt = $execution->settlement();
        self::assertNotNull($receipt);

        return [$thrown, $receipt, $ran, $session];
    }

    private static function pdo(int $mode = PDO::ERRMODE_EXCEPTION): MatchedMutationScriptedPdo
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->errorMode = $mode;
        $pdo->reportDiagnosticOnThrow = false;

        return $pdo;
    }

    private static function assertNothingStarted(MatchedMutationScriptedPdo $pdo, TransactionAttemptSettlementDTO $receipt, bool $ran): void
    {
        self::assertFalse($ran, 'No callback runs for a failed admission.');
        self::assertNotContains('begin', $pdo->trace, 'No START was dispatched.');
        self::assertSame([], $pdo->controls);
        self::assertSame(Stage::Admission, $receipt->failureStage);
        self::assertSame(Outcome::NotStarted, $receipt->transactionOutcome);
        self::assertSame(HostAction::StopAndReconcileConnection, $receipt->hostAction);
    }

    public function testAQualifiedIdleConnectionIsAdmittedThroughTheProductionAdapter(): void
    {
        $pdo = self::pdo();
        [, , , $session] = self::admission($pdo);

        self::assertSame('14', $session, 'A proven idle, eligible, strict connection is admitted with its session id.');
    }

    public function testActivityDriftBetweenTheHintAndTheProbeIsAnUnconfirmedLibraryOriginAdmission(): void
    {
        $pdo = self::pdo();
        $pdo->hostStartAt = ['query:probe:1'];
        [$thrown, $receipt, $ran] = self::admission($pdo);

        self::assertInstanceOf(TransactionExecutionException::class, $thrown);
        self::assertSame(TransactionExecutionException::class, $thrown::class);
        self::assertInstanceOf(MatchedMutationExecutionException::class, $thrown->getPrevious(), 'The detected drift is the previous, never the escaping type.');
        self::assertNull($receipt->failureSqlState);
        self::assertNull($receipt->failureDriverCode);
        self::assertNothingStarted($pdo, $receipt, $ran);
    }

    /** @return iterable<string, array{int, Throwable|false, bool}> */
    public static function lossDuringCapture(): iterable
    {
        yield 'driver-returned failure' => [PDO::ERRMODE_SILENT, false, true];
        yield 'external driver throw' => [PDO::ERRMODE_EXCEPTION, new PDOException('driver'), false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lossDuringCapture')]
    public function testAuthorityLostWhileTheAdmissionDiagnosticIsCapturedYieldsNullFactsAndNoFurtherDriverCall(int $mode, Throwable|false $fault, bool $translated): void
    {
        $open = true;
        $pdo = self::pdo($mode);
        $pdo->faults['query:probe'] = $fault;
        $pdo->pdoErrorInfo = ['HY000', 2013, 'm'];
        $pdo->onDiagnostic = static function () use (&$open): void {
            $open = false; // Lost while the diagnostic read is in flight.
        };
        [$thrown, $receipt, $ran] = self::admission($pdo, static function () use (&$open): bool {
            return $open;
        });

        self::assertNotNull($thrown);
        if ($translated) {
            self::assertSame(TransactionExecutionException::class, $thrown::class);
            self::assertInstanceOf(MatchedMutationExecutionException::class, $thrown->getPrevious());
        } else {
            self::assertSame($fault, $thrown, 'The exact external object escapes.');
        }
        self::assertNull($receipt->failureSqlState, 'No fact survives a loss during its own capture.');
        self::assertNull($receipt->failureDriverCode);
        self::assertSame(1, $pdo->diagnosticReads);
        self::assertSame(['hint', 'query:probe'], $pdo->trace, 'Nothing reaches the driver after the loss.');
        self::assertNothingStarted($pdo, $receipt, $ran);
    }

    public function testACurrentAuthorityKeepsTheCallsOwnFactsAndNeverTheOtherHandles(): void
    {
        $pdo = self::pdo(PDO::ERRMODE_SILENT);
        $pdo->faults['query:probe'] = false;
        $pdo->pdoErrorInfo = ['HY000', 2013, 'connection handle'];
        $pdo->statementErrorInfo = ['23000', 1062, 'must never be read'];
        [$thrown, $receipt, $ran] = self::admission($pdo);

        self::assertNotNull($thrown);
        self::assertSame(TransactionExecutionException::class, $thrown::class);
        self::assertSame(['HY000', 2013], [$receipt->failureSqlState, $receipt->failureDriverCode]);
        self::assertNothingStarted($pdo, $receipt, $ran);
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function drivers(): iterable
    {
        $pdo = new MatchedMutationScriptedPdo();
        $statement = $pdo->query('SELECT CONNECTION_ID()');

        yield 'raw PDO' => [$pdo, true];
        yield 'raw statement' => [$statement, true];
        yield 'wrapped PDO' => [new SensitiveParameterValue($pdo), true];
        yield 'statement in an array' => [['k' => [$statement]], true];
        yield 'a closure' => [static fn(): bool => true, false];
        yield 'a plain value' => ['SELECT 1', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('drivers')]
    public function testTheTraceDetectorSeesRawWrappedAndNestedDriversAndNothingElse(mixed $value, bool $expected): void
    {
        self::assertSame($expected, TraceBoundary::carriesDriver($value));
    }
}
