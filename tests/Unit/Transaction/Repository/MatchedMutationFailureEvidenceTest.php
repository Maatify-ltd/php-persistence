<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use ErrorException;
use LogicException;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO as Evidence;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationExecution as Execution;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationFailureRecorder as Recorder;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationTarget as Target;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * S1-U2 at the shared engine seam, driven with the deterministic scripted driver: every actual call or check
 * boundary maps to its own origin and site; the E1 predicate is true only for the intended UPDATE execute under its
 * exact proof; the first record is never replaced. Real duplicate keys on real engines are covered by Integration.
 */
final class MatchedMutationFailureEvidenceTest extends TestCase
{
    private const ROW = [42, 'ABC-001', "\0\xff\x01"];

    private static function plan(): Plan
    {
        return new Plan('fixture', 'rules', [
            'tenant_id' => Domain::integer(0, '18446744073709551615'),
            'code' => Domain::text(),
            'token' => Domain::binary(),
        ], ['effect']);
    }

    /**
     * @param callable(MatchedMutationScriptedPdo): void $arrange
     * @param (callable(MatchedMutationScriptedPdo): bool)|null $reject Answers true once the gate must refuse.
     *
     * @return array{MatchedMutationScriptedPdo, ?Throwable, ?Evidence, Execution}
     */
    private static function scenario(callable $arrange, bool $guarded = false, ?callable $reject = null, bool $bound = true): array
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [self::ROW];
        if ($guarded) {
            $pdo->sqlMode = 'NO_ENGINE_SUBSTITUTION';
        }
        $arrange($pdo);
        $recorder = $bound ? new Recorder() : null;
        $gate = $bound ? static fn(): bool => $reject === null || ! $reject($pdo) : null;
        $execution = new Execution($pdo, $gate, $recorder);
        $plan = self::plan();
        $failure = null;

        try {
            $execution->runTarget(
                Target::identity($plan, $plan->normalizeIdentity(['tenant_id' => 42, 'code' => 'ABC-001', 'token' => "\0\xff\x01"])),
                ['effect' => 'deny'],
                Ownership::Owned,
                $guarded,
            );
        } catch (Throwable $caught) {
            $failure = $caught;
        }
        $settlement = $execution->settlement();
        self::assertNotNull($settlement);

        return [$pdo, $failure, $failure === null || $recorder === null ? null : $recorder->evidenceFor($failure, $settlement), $execution];
    }

    private static function occurrences(MatchedMutationScriptedPdo $pdo, string $call): int
    {
        return count(array_filter($pdo->calls, static fn(string $name): bool => $name === $call));
    }

    /** @return iterable<string, array{string, bool, Site}> Fault key, guarded run and expected site. */
    public static function boundaries(): iterable
    {
        $table = [
            'query:probe' => [Site::SessionProbeQuery, false],
            'fetch:probe' => [Site::SessionProbeFetch, false],
            'close:probe' => [Site::SessionProbeCursorRelease, false],
            'begin' => [Site::TransactionControl, false],
            'prepare:read' => [Site::TargetReadPrepare, false],
            'bind:read' => [Site::TargetReadBind, false],
            'execute:read' => [Site::TargetReadExecute, false],
            'fetch:read' => [Site::TargetReadFetch, false],
            'close:read' => [Site::TargetReadCursorRelease, false],
            'prepare:update' => [Site::TargetUpdatePrepare, false],
            'bind:update' => [Site::TargetUpdateBind, false],
            'execute:update' => [Site::TargetUpdateExecute, false],
            'close:update' => [Site::TargetUpdateCursorRelease, false],
            'commit' => [Site::TransactionControl, false],
            'prepare:warnings' => [Site::DiagnosticPrepare, true],
            'execute:warnings' => [Site::DiagnosticExecute, true],
            'fetch:warnings' => [Site::DiagnosticFetch, true],
            'close:warnings' => [Site::DiagnosticCursorRelease, true],
        ];
        foreach ($table as $key => [$site, $guarded]) {
            yield $key => [$key, $guarded, $site];
        }
    }

    #[DataProvider('boundaries')]
    public function testAReturnedFalseFailureIsDriverReturnedFailureAtItsOwnBoundary(string $key, bool $guarded, Site $site): void
    {
        [$pdo, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($key): void {
            $pdo->faults[$key] = false;
        }, $guarded);

        self::assertNotNull($failure);
        self::assertNotNull($evidence);
        self::assertSame(Source::DriverReturnedFailure, $evidence->source);
        self::assertSame($site, $evidence->site);
        $connectionLevel = in_array($key, ['query:probe', 'prepare:read', 'prepare:update', 'prepare:warnings', 'begin', 'commit'], true);
        self::assertSame($connectionLevel ? 'HY000' : '23000', $evidence->sqlState, 'The codes of the emitting handle, verified after the false return.');
        self::assertSame($connectionLevel ? 2013 : 1062, $evidence->driverCode);
        self::assertSame($site === Site::TargetUpdateExecute, $evidence->verifiedTargetExecuteDuplicate, 'Only the intended UPDATE execute can be a duplicate conflict.');
        self::assertSame($site === Site::TargetUpdateExecute ? PDO::ERRMODE_SILENT : null, $evidence->preCallErrorMode);
    }

    #[DataProvider('boundaries')]
    public function testAThrowingExternalCallIsExternalCallThrewAtItsOwnBoundaryAndPreservesTheExactThrowable(string $key, bool $guarded, Site $site): void
    {
        $thrown = new RuntimeException('external');
        [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($key, $thrown): void {
            $pdo->faults[$key] = $thrown;
        }, $guarded);

        self::assertSame($thrown, $failure, 'The exact Throwable object escapes unchanged.');
        self::assertNotNull($evidence);
        self::assertSame(Source::ExternalCallThrew, $evidence->source);
        self::assertSame($site, $evidence->site);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate, 'A non-PDOException is never a verified conflict.');
        self::assertNull($evidence->sqlState, 'No code is guessed from a non-PDOException.');
        self::assertNull($evidence->driverCode);
    }

    public function testAFetchThatReachesEofIsNotAFailureButAFailingFetchIs(): void
    {
        [, $failure] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->rows = [self::ROW];
        });
        self::assertNull($failure, 'EOF with the success code is the normal end of the read.');

        [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->faults['fetch:read:2'] = false;
        });
        self::assertNotNull($failure);
        self::assertSame(Site::TargetReadFetch, $evidence?->site, 'A failing fetch uses the fetch site.');
    }

    public function testAnErrorCodeCallThatThrowsHasItsOwnSite(): void
    {
        $thrown = new LogicException('errorCode');
        [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($thrown): void {
            $pdo->errorCodeFaults['read'] = $thrown;
        });
        self::assertSame($thrown, $failure);
        self::assertSame(Source::ExternalCallThrew, $evidence?->source);
        self::assertSame(Site::TargetReadErrorCode, $evidence->site);

        [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($thrown): void {
            $pdo->errorCodeFaults['probe'] = $thrown;
        });
        self::assertSame($thrown, $failure);
        self::assertSame(Site::SessionProbeErrorCode, $evidence?->site);

        [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($thrown): void {
            $pdo->errorCodeFaults['warnings'] = $thrown;
        }, true);
        self::assertSame($thrown, $failure);
        self::assertSame(Site::DiagnosticErrorCode, $evidence?->site);
    }

    public function testAttributeActivityAndRowCountThrowsKeepTheirOwnSites(): void
    {
        $thrown = new LogicException('external');

        [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($thrown): void {
            $pdo->hintFault = $thrown;
            $pdo->hintFaultAt = 1;
        });
        self::assertSame($thrown, $failure);
        self::assertSame(Site::SessionProbeActivity, $evidence?->site);

        [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($thrown): void {
            $pdo->rowCountFault = $thrown;
        });
        self::assertSame($thrown, $failure);
        self::assertSame(Site::TargetUpdateRowCount, $evidence?->site);
        self::assertSame(Source::ExternalCallThrew, $evidence->source);

        [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($thrown): void {
            $pdo->oracleNulls = PDO::NULL_EMPTY_STRING;
            $pdo->attributeFaults[PDO::ATTR_ORACLE_NULLS] = $thrown;
        });
        self::assertSame($thrown, $failure);
        self::assertSame(Site::TargetReadAttribute, $evidence?->site);

        [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($thrown): void {
            $pdo->sqlMode = '';
            $pdo->sessionValues['probe:1'] = [14, 1, '8.4.13', null, 1, 1];
            $pdo->oracleNulls = PDO::NULL_EMPTY_STRING;
            $pdo->attributeFaults[PDO::ATTR_ORACLE_NULLS] = $thrown;
        }, true);
        self::assertSame($thrown, $failure);
        self::assertSame(Site::SessionProbeAttribute, $evidence?->site);
    }

    public function testLibraryDetectedConditionsNameTheirOwnCheck(): void
    {
        [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->rows = [[43, 'ABC-001', "\0\xff\x01"]];
        });
        self::assertNotNull($failure);
        self::assertSame(Source::LibraryDetected, $evidence?->source);
        self::assertSame(Site::TargetReadValidation, $evidence->site);
        self::assertNull($evidence->sqlState);

        [, , $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->rows = [self::ROW, self::ROW];
        });
        self::assertSame(Site::TargetReadValidation, $evidence?->site, 'More than one target is a read validation.');

        [, , $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->affected = 2;
        });
        self::assertSame(Source::LibraryDetected, $evidence?->source);
        self::assertSame(Site::TargetUpdateRowCount, $evidence->site);

        [, , $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->autocommit = 0;
        });
        self::assertSame(Source::LibraryDetected, $evidence?->source);
        self::assertSame(Site::AdmissionEligibility, $evidence->site);

        [, , $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->sessionValues['probe:3'] = [14, 1, '8.4.13', 'STRICT_TRANS_TABLES', 1, 1];
        });
        self::assertSame(Source::LibraryDetected, $evidence?->source);
        self::assertSame(Site::Confirmation, $evidence->site, 'A detected session mismatch in a confirmation.');

        [, , $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->sessionValues['probe:1'] = [14, 1, '8.4.13', null, 1, 1];
        });
        self::assertSame(Site::SessionProbeValidation, $evidence?->site);

        [, , $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->warningRows = [[1]];
            $pdo->sqlMode = 'NO_ENGINE_SUBSTITUTION';
        }, true);
        self::assertSame(Source::LibraryDetected, $evidence?->source);
        self::assertSame(Site::DiagnosticValidation, $evidence->site, 'A counted warning is a library refusal; the count supplies no codes.');
        self::assertNull($evidence->sqlState);
    }

    public function testTheAuthorityGateIsALibraryDetectionAtItsOwnSite(): void
    {
        [$pdo, $failure, $evidence] = self::scenario(
            static function (MatchedMutationScriptedPdo $pdo): void {},
            false,
            static fn(MatchedMutationScriptedPdo $pdo): bool => self::occurrences($pdo, 'bind:update') >= 4 && self::occurrences($pdo, 'execute:update') === 0,
        );
        self::assertNotNull($failure);
        self::assertSame(Source::LibraryDetected, $evidence?->source);
        self::assertSame(Site::AuthorityGate, $evidence->site);
        self::assertSame(0, self::occurrences($pdo, 'execute:update'), 'Nothing was sent.');
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
    }

    /**
     * @param array{string, int, string|null} $statementDiagnostic
     *
     * @return array{MatchedMutationScriptedPdo, ?Throwable, ?Evidence, Execution}
     */
    private static function updateExecute(int $mode, bool|Throwable $fault, array $statementDiagnostic = ['23000', 1062, 'diagnostic']): array
    {
        return self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($mode, $fault, $statementDiagnostic): void {
            $pdo->errorMode = $mode;
            $pdo->failedStatementDiagnostic = $statementDiagnostic;
            $pdo->handleDiagnostics['execute:update:1'] = $statementDiagnostic;
            $pdo->faults['execute:update'] = $fault === true ? false : $fault;
        });
    }

    private static function duplicate(): PDOException
    {
        $exception = new PDOException('SQLSTATE[23000]: Duplicate entry');
        $exception->errorInfo = ['23000', 1062, 'Duplicate entry'];

        return $exception;
    }

    /** @return iterable<string, array{int}> */
    public static function nonThrowingModes(): iterable
    {
        yield 'silent' => [PDO::ERRMODE_SILENT];
        yield 'warning' => [PDO::ERRMODE_WARNING];
    }

    #[DataProvider('nonThrowingModes')]
    public function testE1TrueForAReturnedDuplicateFailureUnderSilentAndWarning(int $mode): void
    {
        [$pdo, $failure, $evidence] = self::updateExecute($mode, false);

        self::assertNotNull($failure);
        self::assertSame(Source::DriverReturnedFailure, $evidence?->source);
        self::assertSame(Site::TargetUpdateExecute, $evidence->site);
        self::assertTrue($evidence->verifiedTargetExecuteDuplicate);
        self::assertSame($mode, $evidence->preCallErrorMode);
        self::assertSame(['23000', 1062], [$evidence->sqlState, $evidence->driverCode]);
        self::assertSame(Stage::Update, $evidence->settlement->failureStage);
        self::assertSame(Effect::RolledBack, $evidence->settlement->operationOutcome);
        self::assertSame(1, self::occurrences($pdo, 'execute:update'));
    }

    public function testE1TrueForAnExceptionModeDuplicateAndThePreservedPdoException(): void
    {
        $thrown = self::duplicate();
        [, $failure, $evidence] = self::updateExecute(PDO::ERRMODE_EXCEPTION, $thrown);

        self::assertSame($thrown, $failure, 'The original exact PDOException escapes.');
        self::assertSame(Source::ExternalCallThrew, $evidence?->source, 'The source stays the external call.');
        self::assertSame(Site::TargetUpdateExecute, $evidence->site);
        self::assertTrue($evidence->verifiedTargetExecuteDuplicate);
        self::assertSame(PDO::ERRMODE_EXCEPTION, $evidence->preCallErrorMode);
        self::assertSame(['23000', 1062], [$evidence->sqlState, $evidence->driverCode]);
        self::assertSame(['23000', 1062], [$evidence->settlement->sqlState, $evidence->settlement->driverCode], 'The legacy coarse fields keep their own behavior.');
    }

    /** @return iterable<string, array{int, Throwable}> */
    public static function untrustedThrowables(): iterable
    {
        foreach (['silent' => PDO::ERRMODE_SILENT, 'warning' => PDO::ERRMODE_WARNING] as $name => $mode) {
            yield "$name matching-looking PDOException" => [$mode, self::duplicate()];
            yield "$name handler ErrorException" => [$mode, new ErrorException('PDOStatement::execute(): SQLSTATE[23000]', 0, E_WARNING)];
            yield "$name same package type" => [$mode, new \Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException('same type', Stage::Update, '23000', 1062)];
        }
    }

    #[DataProvider('untrustedThrowables')]
    public function testAThrowableFromWarningOrSilentRemainsExternalAndNeverAVerifiedConflict(int $mode, Throwable $thrown): void
    {
        [, $failure, $evidence] = self::updateExecute($mode, $thrown);

        self::assertSame($thrown, $failure);
        self::assertSame(Source::ExternalCallThrew, $evidence?->source);
        self::assertSame(Site::TargetUpdateExecute, $evidence->site);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        self::assertSame($mode, $evidence->preCallErrorMode, 'The mode actually read before dispatch, not a catch-time value.');
        self::assertNull($evidence->sqlState);
        self::assertNull($evidence->driverCode);
    }

    public function testAnErrorModeChangedDuringTheErrorIsADriftAndNeverAConflict(): void
    {
        // Pre-call EXCEPTION, then a Host handler flips the mode while the error is handled: catch-time evidence
        // alone cannot prove the first mode, and the drift is detected.
        $thrown = self::duplicate();
        [$pdo, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($thrown): void {
            $pdo->errorMode = PDO::ERRMODE_EXCEPTION;
            $pdo->handleDiagnostics['execute:update:1'] = ['23000', 1062, 'diagnostic'];
            $pdo->faults['execute:update'] = $thrown;
            $pdo->onEvent = static function (string $event) use ($pdo): void {
                if ($event === 'execute:update:1') {
                    $pdo->errorMode = PDO::ERRMODE_WARNING;
                }
            };
        });

        self::assertSame($thrown, $failure);
        self::assertSame(PDO::ERRMODE_EXCEPTION, $evidence?->preCallErrorMode);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        self::assertNull($evidence->sqlState);
        self::assertSame(Source::ExternalCallThrew, $evidence->source);
        self::assertSame(PDO::ERRMODE_WARNING, $pdo->errorMode);
    }

    public function testAHandlerThatSwitchesWarningToExceptionDuringTheErrorNeverVerifiesAConflict(): void
    {
        $thrown = self::duplicate();
        [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($thrown): void {
            $pdo->errorMode = PDO::ERRMODE_WARNING;
            $pdo->handleDiagnostics['execute:update:1'] = ['23000', 1062, 'diagnostic'];
            $pdo->faults['execute:update'] = $thrown;
            $pdo->onEvent = static function (string $event) use ($pdo): void {
                if ($event === 'execute:update:1') {
                    $pdo->errorMode = PDO::ERRMODE_EXCEPTION;
                }
            };
        });

        self::assertSame($thrown, $failure);
        self::assertSame(PDO::ERRMODE_WARNING, $evidence?->preCallErrorMode);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        self::assertNull($evidence->sqlState, 'The pre-call mode, not the changed catch-time mode, decides.');
    }

    public function testNonDuplicateConflictsAreVerifiedCodesButNeverTheDuplicateFlag(): void
    {
        $fk = new PDOException('SQLSTATE[23000]: foreign key');
        $fk->errorInfo = ['23000', 1452, 'fk'];
        [, , $evidence] = self::updateExecute(PDO::ERRMODE_EXCEPTION, $fk, ['23000', 1452, 'fk']);
        self::assertNotNull($evidence);
        self::assertSame(['23000', 1452], [$evidence->sqlState, $evidence->driverCode]);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);

        [, , $evidence] = self::updateExecute(PDO::ERRMODE_SILENT, false, ['23000', 1451, 'fk']);
        self::assertSame(Source::DriverReturnedFailure, $evidence?->source);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);

        $other = new PDOException('SQLSTATE[HY000]: lost');
        $other->errorInfo = ['HY000', 1062, 'not the sqlstate'];
        [, , $evidence] = self::updateExecute(PDO::ERRMODE_EXCEPTION, $other, ['HY000', 1062, 'x']);
        self::assertNotNull($evidence);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate, 'The pair is exact: code 1062 alone is not enough.');
    }

    public function testHandleEvidenceThatDoesNotMatchTheThrownErrorInfoVerifiesNothing(): void
    {
        $thrown = self::duplicate();
        [, $failure, $evidence] = self::updateExecute(PDO::ERRMODE_EXCEPTION, $thrown, ['23000', 1048, 'another error']);

        self::assertSame($thrown, $failure);
        self::assertFalse($evidence?->verifiedTargetExecuteDuplicate);
        self::assertNull($evidence->sqlState);
        self::assertNull($evidence->driverCode);
    }

    public function testAReturnedFailureWithoutHandleEvidenceKeepsItsOriginButInventsNoCodes(): void
    {
        [, , $evidence] = self::updateExecute(PDO::ERRMODE_SILENT, false, ['00000', 0, null]);

        self::assertSame(Source::DriverReturnedFailure, $evidence?->source);
        self::assertSame(Site::TargetUpdateExecute, $evidence->site);
        self::assertNull($evidence->sqlState);
        self::assertNull($evidence->driverCode);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
    }

    public function testAFailedModeReadBeforeDispatchIsItsOwnFirstThrowableAndSendsNothing(): void
    {
        $thrown = new LogicException('mode read');
        [$pdo, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($thrown): void {
            $pdo->attributeFaults[PDO::ATTR_ERRMODE] = $thrown;
        });

        self::assertSame($thrown, $failure);
        self::assertSame(Source::ExternalCallThrew, $evidence?->source);
        self::assertSame(Site::TargetUpdateErrorMode, $evidence->site);
        self::assertNull($evidence->preCallErrorMode, 'An unproven mode is null.');
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        self::assertSame(0, self::occurrences($pdo, 'execute:update'), 'The UPDATE was not sent.');
        self::assertSame(Effect::NoWrite, $evidence->settlement->operationOutcome, 'No dispatch marker was recorded for the never-sent UPDATE.');
    }

    public function testAuthorityLostDuringCaptureReadsNoDiagnosticAndVerifiesNothing(): void
    {
        $thrown = self::duplicate();
        $reads = null;
        [$pdo, $failure, $evidence] = self::scenario(
            static function (MatchedMutationScriptedPdo $pdo) use ($thrown): void {
                $pdo->errorMode = PDO::ERRMODE_EXCEPTION;
                $pdo->handleDiagnostics['execute:update:1'] = ['23000', 1062, 'diagnostic'];
                $pdo->faults['execute:update'] = $thrown;
            },
            false,
            static function (MatchedMutationScriptedPdo $pdo) use (&$reads): bool {
                if (self::occurrences($pdo, 'execute:update') >= 1) {
                    $reads ??= $pdo->diagnosticReads;

                    return true;
                }

                return false;
            },
        );

        self::assertSame($thrown, $failure);
        self::assertSame($reads, $pdo->diagnosticReads, 'No diagnostic read after the authority was lost.');
        self::assertSame(Source::ExternalCallThrew, $evidence?->source);
        self::assertSame(Site::TargetUpdateExecute, $evidence->site);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        self::assertNull($evidence->sqlState);
    }

    public function testTheErrorModeIsReadOnceAfterTheLastBindAndBeforeTheUpdateOnlyOnTheBoundPath(): void
    {
        [$pdo, $failure] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {});
        self::assertNull($failure);
        self::assertSame(1, count(array_filter($pdo->attributeLog, static fn(int $attribute): bool => $attribute === PDO::ATTR_ERRMODE)), 'One actual read before the intended execute.');

        [$unbound, $failure] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {}, false, null, false);
        self::assertNull($failure);
        self::assertNotContains(PDO::ATTR_ERRMODE, $unbound->attributeLog, 'The unbound path adds no mode read.');
    }

    public function testTheModeIsReadBeforeTheDispatchMarkerAndAfterTheGate(): void
    {
        $order = [];
        [$pdo] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use (&$order): void {
            $pdo->onEvent = static function (string $event) use (&$order, $pdo): void {
                if ($event === 'execute:update:1') {
                    $order[] = 'execute@' . count($pdo->attributeLog);
                }
            };
        });
        self::assertNotEmpty($order);
        $modeReads = array_keys(array_filter($pdo->attributeLog, static fn(int $attribute): bool => $attribute === PDO::ATTR_ERRMODE));
        self::assertCount(1, $modeReads);
        self::assertSame('execute@' . ($modeReads[0] + 1), $order[0], 'The mode read is the last attribute read before the execute.');
    }

    public function testTheFirstRecordSurvivesEveryLaterFailureAndCleanup(): void
    {
        $first = self::duplicate();
        [$pdo, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($first): void {
            $pdo->errorMode = PDO::ERRMODE_EXCEPTION;
            $pdo->handleDiagnostics['execute:update:1'] = ['23000', 1062, 'diagnostic'];
            $pdo->faults['execute:update'] = $first;
            $pdo->faults['rollback'] = new RuntimeException('cleanup also fails');
        });

        self::assertSame($first, $failure);
        self::assertSame(Site::TargetUpdateExecute, $evidence?->site, 'A later cleanup failure never replaces the first record.');
        self::assertTrue($evidence->verifiedTargetExecuteDuplicate);
        self::assertContains('rollback', $pdo->controls);
    }

    public function testEvidenceForAnotherThrowableIsUnattributedAndUsesNoOtherFact(): void
    {
        $recorder = new Recorder();
        $first = new RuntimeException('first');
        $recorder->record($first, Source::ExternalCallThrew, Site::TargetUpdateExecute, 2, '23000', 1062, true);
        [, , , $execution] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {});
        $settlement = $execution->settlement();
        self::assertNotNull($settlement);

        $unrelated = $recorder->evidenceFor(new RuntimeException('translated'), $settlement);
        self::assertSame(Source::Unattributed, $unrelated->source);
        self::assertNull($unrelated->site);
        self::assertNull($unrelated->preCallErrorMode);
        self::assertNull($unrelated->sqlState);
        self::assertNull($unrelated->driverCode);
        self::assertFalse($unrelated->verifiedTargetExecuteDuplicate);
        self::assertSame($settlement, $unrelated->settlement);

        $exact = $recorder->evidenceFor($first, $settlement);
        self::assertTrue($exact->verifiedTargetExecuteDuplicate);

        $secondThenFirst = new Recorder();
        $second = new RuntimeException('second');
        $secondThenFirst->record($second, Source::LibraryDetected, Site::Confirmation);
        $secondThenFirst->record($first, Source::ExternalCallThrew, Site::TargetUpdateExecute);
        self::assertSame(Site::Confirmation, $secondThenFirst->evidenceFor($second, $settlement)->site, 'The first record wins and is never replaced.');
        self::assertSame(Source::Unattributed, $secondThenFirst->evidenceFor($first, $settlement)->source, 'A later failure is not disclosed as the first.');
    }

    public function testRecordedCodesAreAlwaysAVerifiedPair(): void
    {
        $recorder = new Recorder();
        $failure = new RuntimeException('x');
        $recorder->record($failure, Source::DriverReturnedFailure, Site::TargetReadExecute, null, '23000', null);
        [, , , $execution] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {});
        $settlement = $execution->settlement();
        self::assertNotNull($settlement);
        $evidence = $recorder->evidenceFor($failure, $settlement);
        self::assertNull($evidence->sqlState, 'A SQLSTATE without its driver code is not a verified pair.');
        self::assertNull($evidence->driverCode);
    }
}
