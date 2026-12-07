<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO as Evidence;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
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
 * S1-U2 remediation evidence at the shared engine seam: authority continuity around the pre-call mode read and
 * around proof capture, handle selection of the diagnostics, and what a false fetch proves.
 */
final class MatchedMutationFailureProofContinuityTest extends TestCase
{
    /** @return PDOException A thrown duplicate key as the driver reports it. */
    private static function duplicate(): PDOException
    {
        $failure = new PDOException('duplicate');
        $failure->errorInfo = ['23000', 1062, 'Duplicate entry'];

        return $failure;
    }

    /**
     * @param callable(MatchedMutationScriptedPdo): void $arrange
     * @param (callable(MatchedMutationScriptedPdo): bool)|null $reject Answers true once the gate must refuse.
     * @param list<string> $order Receives the gate and execute order.
     *
     * @return array{MatchedMutationScriptedPdo, ?Throwable, ?Evidence, Execution}
     */
    private static function scenario(callable $arrange, ?callable $reject = null, bool $guarded = false, array &$order = []): array
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->rows = [[42, 'ABC-001', "\0\xff\x01"]];
        $pdo->errorMode = PDO::ERRMODE_EXCEPTION;
        if ($guarded) {
            $pdo->sqlMode = 'NO_ENGINE_SUBSTITUTION';
        }
        $arrange($pdo);
        $previous = $pdo->onEvent;
        $pdo->onEvent = static function (string $event) use ($previous, &$order): void {
            if ($event === 'execute:update:1') {
                $order[] = 'execute';
            }
            if ($previous !== null) {
                $previous($event);
            }
        };
        $recorder = new Recorder();
        $gate = static function () use ($pdo, $reject, &$order): bool {
            $modeReads = count(array_filter($pdo->attributeLog, static fn(int $attribute): bool => $attribute === PDO::ATTR_ERRMODE));
            $order[] = "gate:$modeReads";

            return $reject === null || !$reject($pdo);
        };
        $execution = new Execution($pdo, $gate, $recorder);
        $plan = new Plan('fixture', 'rules', [
            'tenant_id' => Domain::integer(0, '18446744073709551615'),
            'code' => Domain::text(),
            'token' => Domain::binary(),
        ], ['effect']);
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

        return [$pdo, $failure, $failure === null ? null : $recorder->evidenceFor($failure, $settlement), $execution];
    }

    private static function modeReads(MatchedMutationScriptedPdo $pdo): int
    {
        return count(array_filter($pdo->attributeLog, static fn(int $attribute): bool => $attribute === PDO::ATTR_ERRMODE));
    }

    public function testAuthorityIsConfirmedAgainAfterTheModeReadAndBeforeTheMarkerAndExecute(): void
    {
        $order = [];
        [$pdo, $failure] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {}, null, false, $order);

        self::assertNull($failure);
        $execute = array_search('execute', $order, true);
        self::assertIsInt($execute);
        self::assertSame(['gate:0', 'gate:1'], array_slice($order, $execute - 2, 2), 'gate, mode read, gate, then execute with no gate after the marker');
        self::assertSame(1, self::modeReads($pdo));
    }

    public function testAuthorityLostDuringTheSuccessfulModeReadSendsNothing(): void
    {
        $order = [];
        [$pdo, $failure, $evidence, $execution] = self::scenario(
            static function (MatchedMutationScriptedPdo $pdo): void {},
            static fn(MatchedMutationScriptedPdo $pdo): bool => self::modeReads($pdo) >= 1 && !in_array('execute:update', $pdo->calls, true),
            false,
            $order,
        );

        self::assertInstanceOf(MatchedMutationExecutionException::class, $failure);
        self::assertSame(0, self::occurrences($pdo, 'execute:update'), 'The UPDATE was never sent.');
        self::assertSame(1, self::modeReads($pdo), 'No further mode read follows the loss.');
        self::assertSame(Effect::NoWrite, $execution->settlement()?->operationOutcome);
        self::assertNotNull($evidence);
        self::assertSame(Source::LibraryDetected, $evidence->source);
        self::assertSame(Site::AuthorityGate, $evidence->site);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        $lastBeforeLoss = array_search('bind:update', $pdo->calls, true);
        self::assertIsInt($lastBeforeLoss);
        self::assertSame([], array_values(array_intersect(array_slice($pdo->calls, $lastBeforeLoss + 4), ['execute:update', 'close:update'])), 'No driver call after the loss.');
    }

    private static function occurrences(MatchedMutationScriptedPdo $pdo, string $call): int
    {
        return count(array_filter($pdo->calls, static fn(string $name): bool => $name === $call));
    }

    public function testAuthorityLostWhileTheThrownProofIsBeingCapturedPublishesNoDuplicate(): void
    {
        $failure = self::duplicate();
        [, $thrown, $evidence] = self::scenario(
            static function (MatchedMutationScriptedPdo $pdo) use ($failure): void {
                $pdo->faults['execute:update'] = $failure;
            },
            // Lost only once the post-call mode read has completed: the proof is whole but authority ended inside it.
            static fn(MatchedMutationScriptedPdo $pdo): bool => self::modeReads($pdo) >= 2,
        );

        self::assertSame($failure, $thrown, 'The original Throwable escapes unchanged.');
        self::assertNotNull($evidence);
        self::assertSame(Source::ExternalCallThrew, $evidence->source);
        self::assertSame(Site::TargetUpdateExecute, $evidence->site);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        self::assertNull($evidence->sqlState);
        self::assertNull($evidence->driverCode);
    }

    public function testAuthorityLostWhileTheReturnedFailureProofIsBeingReadPublishesNoPair(): void
    {
        $mark = new class {
            public ?int $base = null;
        };
        [, $thrown, $evidence] = self::scenario(
            static function (MatchedMutationScriptedPdo $pdo) use ($mark): void {
                $pdo->faults['execute:update'] = false;
                $pdo->errorMode = PDO::ERRMODE_SILENT;
                $pdo->onEvent = static function (string $event) use ($pdo, $mark): void {
                    if ($event === 'execute:update:1') {
                        $mark->base = $pdo->diagnosticReads;
                    }
                };
            },
            static function (MatchedMutationScriptedPdo $pdo) use ($mark): bool {
                return $mark->base !== null && $pdo->diagnosticReads > $mark->base;
            },
        );

        self::assertInstanceOf(MatchedMutationExecutionException::class, $thrown);
        self::assertNotNull($evidence);
        self::assertSame(Source::DriverReturnedFailure, $evidence->source);
        self::assertSame(Site::TargetUpdateExecute, $evidence->site);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        self::assertNull($evidence->sqlState);
        self::assertNull($evidence->driverCode);
    }

    public function testProofCapturedBeforeALaterLossStaysPublished(): void
    {
        $failure = self::duplicate();
        [, $thrown, $evidence] = self::scenario(
            static function (MatchedMutationScriptedPdo $pdo) use ($failure): void {
                $pdo->faults['execute:update'] = $failure;
            },
            static fn(MatchedMutationScriptedPdo $pdo): bool => self::occurrences($pdo, 'close:update') >= 1,
        );

        self::assertSame($failure, $thrown);
        self::assertNotNull($evidence);
        self::assertTrue($evidence->verifiedTargetExecuteDuplicate);
        self::assertSame('23000', $evidence->sqlState);
        self::assertSame(1062, $evidence->driverCode);
    }

    /** @return iterable<string, array{callable(MatchedMutationScriptedPdo): void}> */
    public static function unreadableDiagnostics(): iterable
    {
        $throws = static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->errorInfoFault = new RuntimeException('diagnostic unavailable');
        };
        $reportsNothing = static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->statementErrorInfo = ['00000', null, null];
        };
        yield 'errorInfo throws' => [$throws];
        yield 'errorInfo reports nothing' => [$reportsNothing];
    }

    /** @param callable(MatchedMutationScriptedPdo): void $break */
    #[DataProvider('unreadableDiagnostics')]
    public function testMissingOrThrowingDiagnosticsNeverVerifyADuplicate(callable $break): void
    {
        foreach ([true, false] as $thrownCase) {
            $failure = self::duplicate();
            [, $thrown, $evidence] = self::scenario(
                static function (MatchedMutationScriptedPdo $pdo) use ($failure, $thrownCase, $break): void {
                    $pdo->faults['execute:update'] = $thrownCase ? $failure : false;
                    $previous = $pdo->onEvent;
                    $pdo->onEvent = static function (string $event) use ($pdo, $break, $previous): void {
                        if ($event === 'execute:update:1') {
                            $break($pdo);
                        }
                        if ($previous !== null) {
                            $previous($event);
                        }
                    };
                },
            );

            self::assertNotNull($thrown);
            self::assertNotNull($evidence);
            self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
            self::assertNull($evidence->sqlState);
            self::assertNull($evidence->driverCode);
            self::assertSame($thrownCase ? Source::ExternalCallThrew : Source::DriverReturnedFailure, $evidence->source);
        }
    }

    public function testTheEmittingStatementIsTheOneWhoseDiagnosticDecides(): void
    {
        $matches = static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->statementErrorInfo = ['23000', 1062, 'statement'];
            $pdo->pdoErrorInfo = ['HY000', 2006, 'connection'];
        };
        $contradicts = static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->statementErrorInfo = ['HY000', 2006, 'statement'];
            $pdo->pdoErrorInfo = ['23000', 1062, 'connection'];
        };
        foreach ([true, false] as $thrownCase) {
            foreach ([[$matches, true], [$contradicts, false]] as [$diagnostics, $expected]) {
                $failure = self::duplicate();
                [, , $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($failure, $thrownCase, $diagnostics): void {
                    $pdo->faults['execute:update'] = $thrownCase ? $failure : false;
                    $pdo->reportDiagnosticOnThrow = false;
                    $previous = $pdo->onEvent;
                    $pdo->onEvent = static function (string $event) use ($pdo, $diagnostics, $previous): void {
                        if ($event === 'execute:update:1') {
                            $diagnostics($pdo);
                        }
                        if ($previous !== null) {
                            $previous($event);
                        }
                    };
                });

                self::assertNotNull($evidence);
                self::assertSame($expected, $evidence->verifiedTargetExecuteDuplicate, $thrownCase ? 'thrown' : 'returned false');
            }
        }
    }

    public function testTheIntendedUpdateStatementIsChosenOverAnotherStatementOfTheSameOperation(): void
    {
        $update = ['23000', 1062, 'update'];
        $other = ['HY000', 2006, 'precreated diagnostic'];
        foreach ([true, false] as $thrownCase) {
            foreach ([[$update, $other, true], [$other, $update, false]] as [$onUpdate, $onDiagnostic, $expected]) {
                $failure = self::duplicate();
                [, , $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($failure, $thrownCase, $onUpdate, $onDiagnostic): void {
                    $pdo->faults['execute:update'] = $thrownCase ? $failure : false;
                    $pdo->reportDiagnosticOnThrow = false;
                    $previous = $pdo->onEvent;
                    $pdo->onEvent = static function (string $event) use ($pdo, $onUpdate, $onDiagnostic, $previous): void {
                        if ($event === 'execute:update:1') {
                            $pdo->statementErrorInfoByName = ['update' => $onUpdate, 'warnings' => $onDiagnostic];
                            $pdo->pdoErrorInfo = $onDiagnostic;
                        }
                        if ($previous !== null) {
                            $previous($event);
                        }
                    };
                }, null, true);

                self::assertNotNull($evidence);
                self::assertSame($expected, $evidence->verifiedTargetExecuteDuplicate, ($thrownCase ? 'thrown' : 'returned false') . ($expected ? ' matching update' : ' conflicting update'));
                self::assertSame($expected, $evidence->sqlState === '23000', 'The pair of the diagnostic statement is never taken for the update.');
            }
        }
    }

    public function testAnUnrecognizedPreCallModeDisqualifiesOnlyTheThrownPathAndIsPublishedAsNull(): void
    {
        foreach ([true, false] as $thrownCase) {
            $failure = self::duplicate();
            [, , $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($failure, $thrownCase): void {
                $pdo->faults['execute:update'] = $thrownCase ? $failure : false;
                $pdo->reportDiagnosticOnThrow = false;
                $pdo->errorMode = 99; // The mode read before dispatch succeeds with a value PDO does not define.
                $pdo->onEvent = static function (string $event) use ($pdo): void {
                    if ($event === 'execute:update:1') {
                        $pdo->errorMode = PDO::ERRMODE_EXCEPTION; // Exception mode at catch time.
                        $pdo->statementErrorInfo = ['23000', 1062, 'fresh evidence'];
                    }
                };
            });

            self::assertNotNull($evidence);
            self::assertNull($evidence->preCallErrorMode, 'An unrecognized value is never published.');
            self::assertSame(Site::TargetUpdateExecute, $evidence->site);
            if ($thrownCase) {
                self::assertSame(Source::ExternalCallThrew, $evidence->source);
                self::assertFalse($evidence->verifiedTargetExecuteDuplicate, 'The thrown path needs a recognized exception mode read before dispatch.');
                self::assertNull($evidence->sqlState);
                self::assertNull($evidence->driverCode);
            } else {
                self::assertSame(Source::DriverReturnedFailure, $evidence->source);
                self::assertTrue($evidence->verifiedTargetExecuteDuplicate, 'The returned-false predicate does not depend on the mode value.');
                self::assertSame('23000', $evidence->sqlState);
                self::assertSame(1062, $evidence->driverCode);
            }
        }
    }

    /** @return iterable<string, array{string, Site, bool}> Fault key, expected site and whether the pre-call mode drifts to exception mode. */
    public static function hostRaisedFailures(): iterable
    {
        yield 'update execute' => ['execute:update', Site::TargetUpdateExecute, false];
        yield 'update execute after a mode drift' => ['execute:update', Site::TargetUpdateExecute, true];
        yield 'read execute' => ['execute:read', Site::TargetReadExecute, false];
    }

    #[DataProvider('hostRaisedFailures')]
    public function testASecondaryFailureWhileReadingTheCaughtDiagnosticNeverReplacesTheFirstThrowable(string $fault, Site $site, bool $drift): void
    {
        // A Host-raised subclass whose diagnostic property is unset behind an accessor that throws.
        $hostRaised = new HostRaisedPdoException('original');
        [, $thrown, $evidence, $execution] = self::scenario(
            static function (MatchedMutationScriptedPdo $pdo) use ($fault, $hostRaised, $drift): void {
                $pdo->faults[$fault] = $hostRaised;
                $pdo->reportDiagnosticOnThrow = false; // The fixture itself must not read the property first.
                $pdo->errorMode = $drift ? PDO::ERRMODE_WARNING : PDO::ERRMODE_EXCEPTION;
                $pdo->onEvent = static function (string $event) use ($pdo, $fault, $drift): void {
                    if ($event === $fault . ':1') {
                        $pdo->statementErrorInfo = ['23000', 1062, 'fresh evidence of the emitting handle'];
                        if ($drift) {
                            $pdo->errorMode = PDO::ERRMODE_EXCEPTION; // The Host handler changed the mode before the catch.
                        }
                    }
                };
            },
        );

        self::assertSame($hostRaised, $thrown, 'The exact original escapes, never the secondary failure.');
        self::assertNotNull($evidence);
        self::assertSame(Source::ExternalCallThrew, $evidence->source);
        self::assertSame($site, $evidence->site);
        self::assertNull($evidence->sqlState);
        self::assertNull($evidence->driverCode);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        self::assertSame($execution->settlement(), $evidence->settlement);
    }

    /** @return iterable<string, array{string, string, Site, Site, string}> */
    public static function falseFetches(): iterable
    {
        yield 'target read' => ['fetch:read', 'read', Site::TargetReadValidation, Site::TargetReadFetch, 'target'];
        yield 'session probe' => ['fetch:probe', 'probe', Site::SessionProbeValidation, Site::SessionProbeFetch, 'probe'];
        yield 'diagnostic' => ['fetch:warnings', 'warnings', Site::DiagnosticValidation, Site::DiagnosticFetch, 'diagnostic'];
    }

    #[DataProvider('falseFetches')]
    public function testAFalseFetchWithAMissingOrMalformedCodeIsALibraryRefusalNotADriverFailure(string $fault, string $statement, Site $validation, Site $fetchSite, string $kind): void
    {
        foreach ([null, 'xyz', '2300', '23000 ', 'abcde'] as $code) {
            [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($fault, $statement, $code): void {
                $pdo->faults[$fault] = false;
                $pdo->errorCodeValues[$statement] = $code;
            }, null, $kind === 'diagnostic');

            self::assertInstanceOf(MatchedMutationExecutionException::class, $failure, 'The published refusal is unchanged.');
            self::assertNotNull($evidence);
            self::assertSame(Source::LibraryDetected, $evidence->source, var_export($code, true));
            self::assertSame($validation, $evidence->site);
            self::assertNull($evidence->sqlState);
            self::assertNull($evidence->driverCode);
            self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        }
    }

    #[DataProvider('falseFetches')]
    public function testASuccessWarningOrNoDataStatusDoesNotProveAFailedFetch(string $fault, string $statement, Site $validation, Site $fetchSite, string $kind): void
    {
        foreach (['02000', '01000', '01004', '00001'] as $code) {
            [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($fault, $statement, $code): void {
                $pdo->faults[$fault] = false;
                $pdo->errorCodeValues[$statement] = $code;
                $pdo->failedStatementDiagnostic = [$code, 1329, 'status only'];
            }, null, $kind === 'diagnostic');

            self::assertInstanceOf(MatchedMutationExecutionException::class, $failure, 'The published refusal is unchanged.');
            self::assertNotNull($evidence);
            self::assertSame(Source::LibraryDetected, $evidence->source, $code);
            self::assertSame($validation, $evidence->site);
            self::assertNull($evidence->sqlState);
            self::assertNull($evidence->driverCode);
        }
    }

    #[DataProvider('falseFetches')]
    public function testAnEstablishedFailedFetchIsADriverReturnedFailureAtTheFetchSite(string $fault, string $statement, Site $validation, Site $fetchSite, string $kind): void
    {
        [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($fault): void {
            $pdo->faults[$fault] = false;
            $pdo->failedStatementDiagnostic = ['HY000', 2013, 'lost'];
        }, null, $kind === 'diagnostic');

        self::assertInstanceOf(MatchedMutationExecutionException::class, $failure);
        self::assertNotNull($evidence);
        self::assertSame(Source::DriverReturnedFailure, $evidence->source);
        self::assertSame($fetchSite, $evidence->site);
        self::assertSame('HY000', $evidence->sqlState);
        self::assertSame(2013, $evidence->driverCode);
    }

    #[DataProvider('falseFetches')]
    public function testContradictoryFetchEvidenceKeepsTheSourceButNoCodes(string $fault, string $statement, Site $validation, Site $fetchSite, string $kind): void
    {
        [, $failure, $evidence] = self::scenario(static function (MatchedMutationScriptedPdo $pdo) use ($fault, $statement): void {
            $pdo->faults[$fault] = false;
            $pdo->errorCodeValues[$statement] = 'HY000';
            $pdo->failedStatementDiagnostic = ['23000', 1062, 'other'];
        }, null, $kind === 'diagnostic');

        self::assertInstanceOf(MatchedMutationExecutionException::class, $failure);
        self::assertNotNull($evidence);
        self::assertSame(Source::DriverReturnedFailure, $evidence->source);
        self::assertSame($fetchSite, $evidence->site);
        self::assertNull($evidence->sqlState);
        self::assertNull($evidence->driverCode);
    }

    public function testConfirmedEofIsNormalAndRecordsNothing(): void
    {
        [, $failure] = self::scenario(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->errorCodeValues['read'] = '00000';
        });

        self::assertNull($failure);
    }
}
