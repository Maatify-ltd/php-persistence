<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Repository\TransactionAttemptConnection;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Diagnostic capture of the transaction attempt holder (#132 S1-U3, F142-02 A1-b), scripted driver: simulated
 * evidence of the actual call boundaries, not a native qualification. The ungated holder is the legacy DEC-048 path.
 */
final class TransactionAttemptConnectionDiagnosticsTest extends TestCase
{
    private static function pdo(): MatchedMutationScriptedPdo
    {
        $pdo = new MatchedMutationScriptedPdo();
        $pdo->errorMode = PDO::ERRMODE_EXCEPTION;
        $pdo->reportDiagnosticOnThrow = false;

        return $pdo;
    }

    /** @return array{?Throwable, TransactionAttemptConnection} */
    private static function attempt(TransactionAttemptConnection $holder, \Closure $call): array
    {
        $thrown = null;
        try {
            $call($holder);
        } catch (Throwable $caught) {
            $thrown = $caught;
        }

        return [$thrown, $holder];
    }

    public function testTheUngatedHolderReadsNoDiagnosticsAfterAThrownExecAsInTheBaseline(): void
    {
        $failure = new PDOException('driver');
        $pdo = self::pdo();
        $pdo->faults['begin'] = $failure;
        [$thrown, $holder] = self::attempt(new TransactionAttemptConnection($pdo), static fn(TransactionAttemptConnection $h) => $h->exec('START TRANSACTION READ WRITE'));

        self::assertSame($failure, $thrown);
        self::assertSame(0, $pdo->diagnosticReads);
        self::assertSame([null, null], $holder->failureFacts());
    }

    public function testTheUngatedHolderKeepsTheBaselineFactsAndDiagnosticSemanticsOnAFalseReturn(): void
    {
        $pdo = self::pdo();
        $pdo->faults['begin'] = false;
        [$thrown, $holder] = self::attempt(new TransactionAttemptConnection($pdo), static fn(TransactionAttemptConnection $h) => $h->exec('START TRANSACTION READ WRITE'));
        self::assertNull($thrown);
        self::assertSame(['HY000', 2013], $holder->failureFacts());

        $failing = self::pdo();
        $failing->faults['begin'] = false;
        $failing->errorInfoFault = new RuntimeException('diagnostic read failed');
        [$thrown] = self::attempt(new TransactionAttemptConnection($failing), static fn(TransactionAttemptConnection $h) => $h->exec('START TRANSACTION READ WRITE'));
        self::assertSame($failing->errorInfoFault, $thrown, 'The baseline holder propagated a failing diagnostic read.');
    }

    public function testAnExternalThrowableOfTheGuardTypeIsDecidedByTheCallBoundaryNotByItsType(): void
    {
        $host = new TransactionExecutionException('thrown by the Host or driver call');
        $pdo = self::pdo();
        $pdo->faults['begin'] = $host;
        $pdo->pdoErrorInfo = ['HY000', 2006, 'fresh'];
        [$thrown, $holder] = self::attempt(new TransactionAttemptConnection($pdo, static fn(): bool => true), static fn(TransactionAttemptConnection $h) => $h->exec('START TRANSACTION READ WRITE'));
        self::assertSame($host, $thrown, 'The exact external object escapes.');
        self::assertSame(1, $pdo->diagnosticReads, 'It is an actual driver failure: fresh evidence is read like for any external throw.');
        self::assertSame(['HY000', 2006], $holder->failureFacts());

        $refused = self::pdo();
        [$thrown, $holder] = self::attempt(new TransactionAttemptConnection($refused, static fn(): bool => false), static fn(TransactionAttemptConnection $h) => $h->exec('START TRANSACTION READ WRITE'));
        self::assertInstanceOf(TransactionExecutionException::class, $thrown);
        self::assertSame([], $refused->trace, 'A guard refusal reaches no driver call and reads nothing.');
        self::assertSame([null, null], $holder->failureFacts());
    }

    public function testEachStatementCallUsesItsOwnEmittingHandle(): void
    {
        $pdo = self::pdo();
        $pdo->faults['query:id'] = new PDOException('query');
        $pdo->pdoErrorInfo = ['HY000', 2006, 'connection handle'];
        [, $holder] = self::attempt(new TransactionAttemptConnection($pdo, static fn(): bool => true), static fn(TransactionAttemptConnection $h) => $h->rows('SELECT CONNECTION_ID()'));
        self::assertSame(['HY000', 2006], $holder->failureFacts(), 'A thrown query reads the connection handle.');

        $fetch = self::pdo();
        $fetch->faults['fetch:id'] = new PDOException('fetch');
        $fetch->pdoErrorInfo = ['HY000', 2006, 'connection handle'];
        $fetch->statementErrorInfoByName['id'] = ['23000', 1062, 'statement handle'];
        [, $holder] = self::attempt(new TransactionAttemptConnection($fetch, static fn(): bool => true), static fn(TransactionAttemptConnection $h) => $h->rows('SELECT CONNECTION_ID()'));
        self::assertSame(['23000', 1062], $holder->failureFacts(), 'A thrown fetch reads the statement, never the connection.');
    }

    public function testADiagnosticThatContradictsTheDriversOwnCodeIsNotAFact(): void
    {
        $contradicting = self::pdo();
        $contradicting->faults['fetch:id'] = false;
        $contradicting->errorCodeValues['id'] = '08006';
        $contradicting->statementErrorInfoByName['id'] = ['23000', 1062, 'other statement state'];
        [$thrown, $holder] = self::attempt(new TransactionAttemptConnection($contradicting, static fn(): bool => true), static fn(TransactionAttemptConnection $h) => $h->rows('SELECT CONNECTION_ID()'));
        self::assertNull($thrown);
        self::assertSame([null, null], $holder->failureFacts());

        $agreeing = self::pdo();
        $agreeing->faults['fetch:id'] = false;
        $agreeing->statementErrorInfoByName['id'] = ['HY000', 2013, 'm'];
        [, $holder] = self::attempt(new TransactionAttemptConnection($agreeing, static fn(): bool => true), static fn(TransactionAttemptConnection $h) => $h->rows('SELECT CONNECTION_ID()'));
        self::assertSame(['HY000', 2013], $holder->failureFacts(), 'Positive control: the same state from both reads is kept.');
    }

    public function testAuthorityLostWhileTheDiagnosticIsReadYieldsNoFactsAndNoFurtherDriverCall(): void
    {
        foreach (['returned' => false, 'thrown' => new PDOException('driver')] as $kind => $fault) {
            $open = true;
            $pdo = self::pdo();
            $pdo->faults['begin'] = $fault;
            $pdo->pdoErrorInfo = ['HY000', 2013, 'm'];
            $pdo->onDiagnostic = static function () use (&$open): void {
                $open = false; // Lost while the read is in flight.
            };
            $holder = new TransactionAttemptConnection($pdo, static function () use (&$open): bool {
                return $open;
            });
            [$thrown] = self::attempt($holder, static fn(TransactionAttemptConnection $h) => $h->exec('START TRANSACTION READ WRITE'));

            self::assertSame($kind === 'thrown' ? $fault : null, $thrown, $kind);
            self::assertSame([null, null], $holder->failureFacts(), $kind);
            self::assertSame(1, $pdo->diagnosticReads, $kind);
            [$later] = self::attempt($holder, static fn(TransactionAttemptConnection $h) => $h->rows('SELECT CONNECTION_ID()'));
            self::assertInstanceOf(TransactionExecutionException::class, $later);
            self::assertSame(['begin'], $pdo->trace, "$kind: nothing reaches the driver after the loss.");
        }
    }

    public function testAMissingStatusIsAnUnresolvedObservationNotADiagnosticFact(): void
    {
        $pdo = self::pdo();
        $pdo->faults['fetch:id'] = false;
        $pdo->errorCodeValues['id'] = null;
        $pdo->statementErrorInfoByName['id'] = ['23000', 1062, 'unrelated independent handle facts'];
        [$thrown, $holder] = self::attempt(new TransactionAttemptConnection($pdo, static fn(): bool => true), static fn(TransactionAttemptConnection $h) => $h->rows('SELECT CONNECTION_ID()'));

        self::assertNull($thrown);
        self::assertSame([null, null], $holder->failureFacts());
        self::assertSame(0, $pdo->diagnosticReads, 'No other diagnostic is read to invent a proof.');
        self::assertNotContains('close:id', $pdo->trace, 'The unresolved result is not read as complete.');
    }

    public function testAFailingStatusReadKeepsTheExactThrowableAndAttributesNothingToIt(): void
    {
        $host = new TransactionExecutionException('thrown by the status accessor');
        $pdo = self::pdo();
        $pdo->errorCodeFaults['id'] = $host;
        $pdo->statementErrorInfoByName['id'] = ['23000', 1062, 'facts of the preceding operation'];
        [$thrown, $holder] = self::attempt(new TransactionAttemptConnection($pdo, static fn(): bool => true), static fn(TransactionAttemptConnection $h) => $h->rows('SELECT CONNECTION_ID()'));

        self::assertSame($host, $thrown);
        self::assertSame([null, null], $holder->failureFacts());
        self::assertSame(0, $pdo->diagnosticReads);
    }

    public function testAnAgreeingFailedStatusStillYieldsTheFactsAsTheControl(): void
    {
        $pdo = self::pdo();
        $pdo->faults['fetch:id'] = false;
        $pdo->errorCodeValues['id'] = 'HY000';
        $pdo->statementErrorInfoByName['id'] = ['HY000', 2013, 'm'];
        [$thrown, $holder] = self::attempt(new TransactionAttemptConnection($pdo, static fn(): bool => true), static fn(TransactionAttemptConnection $h) => $h->rows('SELECT CONNECTION_ID()'));

        self::assertNull($thrown);
        self::assertSame(['HY000', 2013], $holder->failureFacts());
    }

    public function testAnExternalSamePackageThrowableAtTheQueryAndStatementBoundariesIsDecidedByTheEmittingCall(): void
    {
        $query = new TransactionExecutionException('external at query');
        $pdo = self::pdo();
        $pdo->faults['query:id'] = $query;
        $pdo->pdoErrorInfo = ['HY000', 2006, 'connection handle'];
        $pdo->statementErrorInfo = ['23000', 1062, 'must not be read'];
        [$thrown, $holder] = self::attempt(new TransactionAttemptConnection($pdo, static fn(): bool => true), static fn(TransactionAttemptConnection $h) => $h->rows('SELECT CONNECTION_ID()'));
        self::assertSame($query, $thrown);
        self::assertSame(['HY000', 2006], $holder->failureFacts(), 'The query throw reads the connection handle.');
        self::assertSame(1, $pdo->diagnosticReads);

        $fetch = new TransactionExecutionException('external at fetch');
        $pdo = self::pdo();
        $pdo->faults['fetch:id'] = $fetch;
        $pdo->pdoErrorInfo = ['HY000', 2006, 'must not be read'];
        $pdo->statementErrorInfoByName['id'] = ['23000', 1062, 'statement handle'];
        [$thrown, $holder] = self::attempt(new TransactionAttemptConnection($pdo, static fn(): bool => true), static fn(TransactionAttemptConnection $h) => $h->rows('SELECT CONNECTION_ID()'));
        self::assertSame($fetch, $thrown);
        self::assertSame(['23000', 1062], $holder->failureFacts(), 'The statement throw reads the statement handle.');
        self::assertSame(1, $pdo->diagnosticReads);
    }

    public function testAGuardRefusalAtTheQueryAndStatementBoundariesReadsNoDiagnostic(): void
    {
        $atQuery = self::pdo();
        [$thrown, $holder] = self::attempt(new TransactionAttemptConnection($atQuery, static fn(): bool => false), static fn(TransactionAttemptConnection $h) => $h->rows('SELECT CONNECTION_ID()'));
        self::assertInstanceOf(TransactionExecutionException::class, $thrown);
        self::assertSame([], $atQuery->trace);
        self::assertSame(0, $atQuery->diagnosticReads);
        self::assertSame([null, null], $holder->failureFacts());

        $calls = 0;
        $atStatement = self::pdo();
        $atStatement->pdoErrorInfo = ['HY000', 2006, 'independent'];
        $atStatement->statementErrorInfo = ['23000', 1062, 'independent'];
        [$thrown, $holder] = self::attempt(
            new TransactionAttemptConnection($atStatement, static function () use (&$calls): bool {
                return ++$calls === 1;
            }),
            static fn(TransactionAttemptConnection $h) => $h->rows('SELECT CONNECTION_ID()'),
        );
        self::assertInstanceOf(TransactionExecutionException::class, $thrown);
        self::assertSame(['query:id'], $atStatement->trace, 'The refusal precedes the statement call.');
        self::assertSame(0, $atStatement->diagnosticReads);
        self::assertSame([null, null], $holder->failureFacts());
    }

    /** @return array{?list<mixed>, ?Throwable, TransactionAttemptConnection} */
    private static function probe(MatchedMutationScriptedPdo $pdo, ?\Closure $gate = null): array
    {
        $result = null;
        [$thrown, $holder] = self::attempt(
            new TransactionAttemptConnection($pdo, $gate ?? static fn(): bool => true),
            static function (TransactionAttemptConnection $h) use (&$result): void {
                $result = $h->rows('SELECT CONNECTION_ID()');
            },
        );

        return [$result, $thrown, $holder];
    }

    public function testACompleteOneRowResultWithConfirmedEofAndAcknowledgedReleaseIsAccepted(): void
    {
        $pdo = self::pdo();
        [$rows, $thrown, $holder] = self::probe($pdo);

        self::assertNull($thrown);
        self::assertSame([[14]], $rows);
        self::assertSame(['query:id', 'fetch:id', 'fetch:id', 'close:id'], $pdo->trace, 'Row, then an actual EOF fetch, then the release.');
        self::assertSame([null, null], $holder->failureFacts());
    }

    public function testAnExtraOrMissingRowIsNeverAnAcceptedCompleteResult(): void
    {
        $extra = self::pdo();
        $extra->queryRows['id'] = [[14], [15]];
        [$rows, , $holder] = self::probe($extra);
        self::assertNull($rows, 'A second row is not a one-row probe result.');
        self::assertNotContains('close:id', $extra->trace);
        self::assertSame([null, null], $holder->failureFacts());

        $none = self::pdo();
        $none->queryRows['id'] = [];
        [$rows] = self::probe($none);
        self::assertSame([], $rows, 'A proven empty result is returned as empty for the engine to refuse by cardinality.');
    }

    /** @return iterable<string, array{?string}> */
    public static function nonAffirmativeEofStatuses(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'warning class' => ['01000'];
        yield 'no-data class' => ['02000'];
        yield 'success-class variant' => ['00001'];
        yield 'malformed' => ['xx'];
        yield 'lowercase' => ['hy000'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonAffirmativeEofStatuses')]
    public function testOnlyAnExplicit00000IsAffirmativeEofAndNothingElseInventsDiagnostics(?string $status): void
    {
        $pdo = self::pdo();
        $pdo->errorCodeValues['id'] = $status;
        $pdo->statementErrorInfoByName['id'] = ['23000', 1062, 'unrelated independent handle facts'];
        [$rows, $thrown, $holder] = self::probe($pdo);

        self::assertNull($thrown);
        self::assertNull($rows);
        self::assertSame([null, null], $holder->failureFacts());
        self::assertSame(0, $pdo->diagnosticReads);
        self::assertNotContains('close:id', $pdo->trace, 'An unconfirmed EOF is not released as if it were complete.');
    }

    public function testAGenuineFailedFetchOutsideTheNonErrorClassesYieldsItsCorrelatedFactsOnly(): void
    {
        $failed = self::pdo();
        $failed->faults['fetch:id:2'] = false;
        $failed->errorCodeValues['id'] = '08006';
        $failed->statementErrorInfoByName['id'] = ['08006', 2013, 'm'];
        [$rows, , $holder] = self::probe($failed);
        self::assertNull($rows);
        self::assertSame(['08006', 2013], $holder->failureFacts());

        $contradicted = self::pdo();
        $contradicted->faults['fetch:id:2'] = false;
        $contradicted->errorCodeValues['id'] = '08006';
        $contradicted->statementErrorInfoByName['id'] = ['23000', 1062, 'other'];
        [$rows, , $holder] = self::probe($contradicted);
        self::assertNull($rows);
        self::assertSame([null, null], $holder->failureFacts());
    }

    public function testAnUnacknowledgedCursorReleaseAndThrownCallsAreNotAccepted(): void
    {
        $close = self::pdo();
        $close->faults['close:id'] = false;
        $close->statementErrorInfoByName['id'] = ['HY000', 2013, 'm'];
        [$rows, , $holder] = self::probe($close);
        self::assertNull($rows);
        self::assertSame(['HY000', 2013], $holder->failureFacts());

        $eof = new PDOException('eof fetch');
        $thrown = self::pdo();
        $thrown->faults['fetch:id:2'] = $eof;
        $thrown->statementErrorInfoByName['id'] = ['HY000', 2006, 'statement'];
        [, $caught, $holder] = self::probe($thrown);
        self::assertSame($eof, $caught);
        self::assertSame(['HY000', 2006], $holder->failureFacts());
        self::assertSame(['query:id', 'fetch:id', 'fetch:id'], $thrown->trace);
    }

    public function testAClosedGateBeforeTheEofStatusOrReleaseReadsAndSendsNothingMore(): void
    {
        foreach ([4 => ['query:id', 'fetch:id', 'fetch:id'], 5 => ['query:id', 'fetch:id', 'fetch:id']] as $refusedAt => $trace) {
            $calls = 0;
            $pdo = self::pdo();
            $pdo->errorCodeValues['id'] = '00000';
            [$rows, $thrown] = self::probe($pdo, static function () use (&$calls, $refusedAt): bool {
                return ++$calls < $refusedAt;
            });
            self::assertNull($rows);
            self::assertInstanceOf(TransactionExecutionException::class, $thrown);
            self::assertSame($trace, $pdo->trace, "Refused at guard $refusedAt.");
            self::assertSame(0, $pdo->diagnosticReads);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function boundRowsBoundaries(): iterable
    {
        yield 'row fetch' => ['fetch'];
        yield 'EOF status read' => ['status'];
        yield 'cursor release' => ['close'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('boundRowsBoundaries')]
    public function testAThrowAtABoundRowsBoundaryKeepsItsIdentityAndNoLibraryFrameCarriesTheDriver(string $boundary): void
    {
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $pdo = self::pdo();
            $created = null;
            $throwHere = static function () use (&$created): void {
                $created = new PDOException('driver threw at the boundary');

                throw $created;
            };
            match ($boundary) {
                'fetch' => $pdo->onEvent = static function (string $event) use ($throwHere): void {
                    if ($event === 'fetch:id:1') {
                        $throwHere();
                    }
                },
                'close' => $pdo->onEvent = static function (string $event) use ($throwHere): void {
                    if ($event === 'close:id:1') {
                        $throwHere();
                    }
                },
                default => $pdo->onDiagnostic = $throwHere,
            };
            [$rows, $thrown] = self::probe($pdo);

            self::assertNull($rows);
            self::assertNotNull($created);
            self::assertSame($created, $thrown, 'The exact driver exception escapes.');
            self::assertSame([], TraceBoundary::driverFrames($thrown), 'The holder and its closures carry no PDO or statement.');
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }
    }
}
