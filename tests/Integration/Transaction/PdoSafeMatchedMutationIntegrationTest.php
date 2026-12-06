<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use LogicException;
use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Tests\Integration\Support\PartnerProcess;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain;
use PDO;
use PDOException;
use PDOStatement;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/** Exercises Safe Matched Mutation through the genuine PDO public entry point on both engines. */
final class PdoSafeMatchedMutationIntegrationTest extends IntegrationTestCase
{
    private PDO $observer;

    private string $parent;

    private string $table;

    protected function setUp(): void
    {
        $this->observer = $this->connect();
        $this->parent = $this->createTable($this->observer, 'matched_parent');
        $this->table = $this->createTable($this->observer, 'matched');
        $this->observer->exec("INSERT INTO {$this->quotedParent()} (id, v) VALUES (7, 0), (8, 0), (9, 0), (10, 0)");
        $this->observer->exec(
            "ALTER TABLE {$this->quotedTable()}
             ADD target_id INT NOT NULL UNIQUE,
             ADD UNIQUE (v),
             ADD FOREIGN KEY (target_id) REFERENCES {$this->quotedParent()} (id)",
        );
    }

    protected function tearDown(): void
    {
        // The child fixture owns the FK. Drop the child first, then let the
        // shared fixture cleanup drop its remaining tables and check residue.
        if (isset($this->table)) {
            $this->observer->exec("DROP TABLE IF EXISTS {$this->quotedTable()}");
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{string, Ownership, bool}> */
    public static function raceCases(): iterable
    {
        foreach (['id', 'target_id'] as $key) {
            foreach (Ownership::cases() as $ownership) {
                foreach ([false, true] as $foundRows) {
                    yield $key . '/' . $ownership->name . '/' . (int) $foundRows => [$key, $ownership, $foundRows];
                }
            }
        }
    }

    #[DataProvider('raceCases')]
    public function testArrivalBetweenAbsenceAndSettlementDoesNotBecomeAFalseMatch(
        string $key,
        Ownership $ownership,
        bool $foundRows,
    ): void {
        // RED control: the former UPDATE then read turns a newly inserted
        // row into a false success even though its business value stayed 20.
        $legacy = $this->eligibleConnection(foundRows: $foundRows);
        $row = $key === 'id' ? '7, 8, 20' : '8, 7, 20';
        if ($ownership === Ownership::JoinHost) {
            self::assertTrue($legacy->beginTransaction());
        }
        try {
            $update = $legacy->prepare("UPDATE {$this->quotedTable()} SET v = 99 WHERE {$key} = 7");
            self::assertInstanceOf(PDOStatement::class, $update);
            self::assertTrue($update->execute());
            self::assertSame(0, $update->rowCount());
            self::assertTrue($update->closeCursor());
            self::assertSame(1, $this->observer->exec("INSERT INTO {$this->quotedTable()} (id, target_id, v) VALUES ($row)"));
            $exists = $legacy->query("SELECT {$key} FROM {$this->quotedTable()} WHERE {$key} = 7 FOR UPDATE");
            self::assertInstanceOf(PDOStatement::class, $exists);
            self::assertNotFalse($exists->fetchColumn(), 'RED: the old predicate now misreports a match.');
            self::assertTrue($exists->closeCursor());
            self::assertSame('20', $this->value($key, 7), 'RED: the original UPDATE never wrote the newly arrived row.');
        } finally {
            if ($legacy->inTransaction()) {
                $legacy->rollBack();
            }
        }
        // Restore a fresh index for the second trial. A DELETE can leave
        // delete-marked records that change which locks an engine takes.
        self::assertNotFalse($this->observer->exec("TRUNCATE TABLE {$this->quotedTable()}"));

        // GREEN: the relay inserts on a second real session after the native
        // locking read but before rollback. It fails if the attempt sends UPDATE.
        $control = $ownership === Ownership::Owned ? 'ROLLBACK AND NO CHAIN NO RELEASE' : 'ROLLBACK TO SAVEPOINT';
        $relay = $this->relay($control, 'matched-arrival', $this->table, $key);
        $pdo = null;
        try {
            $pdo = $this->relayConnection($relay, foundRows: $foundRows);
            if ($ownership === Ownership::JoinHost) {
                self::assertTrue($pdo->beginTransaction());
            }
            $attempt = new PdoSafeMatchedMutationAttempt();
            self::assertFalse($attempt->run($pdo, $this->plan($key), 7, ['v' => 99], $ownership));
            self::assertSame('ARRIVAL AFTER LOCKING READ', $relay->readLine(10.0));
            $joined = $ownership === Ownership::JoinHost;
            self::assertSame($joined, $pdo->inTransaction());
            $this->assertReceipt(
                $attempt,
                Effect::NoMatch,
                $joined ? Transaction::HostActive : Transaction::RolledBack,
                $joined ? Disposition::HostActiveConfirmed : Disposition::IdleConfirmed,
            );
            self::assertSame('20', $this->value($key, 7), 'GREEN: the new row was not modified.');
            if ($joined) {
                self::assertTrue($pdo->rollBack());
            }
        } finally {
            $pdo = null;
            $relay->stop();
        }
    }

    /** @return iterable<string, array{string, bool, Ownership}> */
    public static function lockingReadChallengers(): iterable
    {
        yield 'primary update before owned commit' => ['id', false, Ownership::Owned];
        yield 'secondary delete before owned commit' => ['target_id', true, Ownership::Owned];
        yield 'primary delete through Host release' => ['id', true, Ownership::JoinHost];
        yield 'secondary update through Host release' => ['target_id', false, Ownership::JoinHost];
    }

    #[DataProvider('lockingReadChallengers')]
    public function testLockingReadExcludesAWriterBeforeTheAttemptUpdates(string $key, bool $delete, Ownership $ownership): void
    {
        $this->seedExisting();
        $relay = $this->relay('UPDATE', 'matched-contender', $this->table, $key, $delete ? 'delete' : 'update');
        $pdo = null;
        try {
            $pdo = $this->relayConnection($relay);
            $joined = $ownership === Ownership::JoinHost;
            if ($joined) {
                self::assertTrue($pdo->beginTransaction());
            }
            $attempt = new PdoSafeMatchedMutationAttempt();
            self::assertTrue($attempt->run($pdo, $this->plan($key), $key === 'id' ? 7 : 8, ['v' => 99], $ownership));
            self::assertSame('WRITER TIMED OUT BEFORE UPDATE', $relay->readLine(10.0));
            self::assertSame($joined, $pdo->inTransaction());
            $this->assertReceipt(
                $attempt,
                $joined ? Effect::PendingHost : Effect::Committed,
                $joined ? Transaction::HostActive : Transaction::Committed,
                $joined ? Disposition::HostActiveConfirmed : Disposition::IdleConfirmed,
            );

            $writer = $this->connect();
            $writer->exec('SET SESSION innodb_lock_wait_timeout = 1');
            $sql = $delete
                ? "DELETE FROM {$this->quotedTable()} WHERE id = 7"
                : "UPDATE {$this->quotedTable()} SET v = 42 WHERE id = 7";
            if ($joined) {
                self::assertSame('20', $this->value('id', 7));
                self::assertSame('99', $this->valueOn($pdo, 'id', 7));
                $error = self::failureOf(fn() => $writer->exec($sql));
                self::assertSame(1205, self::driverCode($error));
                self::assertTrue($pdo->commit());
            }
            self::assertSame('99', $this->value('id', 7));
            self::assertSame(1, $writer->exec($sql), 'The rival can write after the transaction ends.');
            self::assertSame($delete ? '' : '42', $this->value('id', 7));
            self::assertSame('21', $this->value('id', 8));
        } finally {
            $pdo = null;
            $relay->stop();
        }
    }

    /** @return iterable<string, array{string, Ownership, string}> */
    public static function missingGapCases(): iterable
    {
        foreach (['id', 'target_id'] as $key) {
            foreach (Ownership::cases() as $ownership) {
                foreach (['READ COMMITTED', 'REPEATABLE READ'] as $isolation) {
                    yield $key . '/' . $ownership->name . '/' . $isolation => [$key, $ownership, $isolation];
                }
            }
        }
    }

    #[DataProvider('missingGapCases')]
    public function testMissingGapFollowsTheIsolationAndNativeSavepointLifetime(
        string $key,
        Ownership $ownership,
        string $isolation,
    ): void {
        self::assertSame(2, $this->observer->exec(
            "INSERT INTO {$this->quotedTable()} (id, target_id, v) VALUES (5, 8, 20), (10, 10, 21)",
        ));
        $writer = $this->connect();
        $writer->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $row = $key === 'id' ? '7, 9, 22' : '8, 7, 22';
        $sql = "INSERT INTO {$this->quotedTable()} (id, target_id, v) VALUES ($row)";
        $marker = "SELECT v FROM {$this->quotedParent()} WHERE id = 11";
        $joined = $ownership === Ownership::JoinHost;
        $repeatableRead = $isolation === 'REPEATABLE READ';
        $retainedAfterUndo = $repeatableRead && $joined && $this->nativeGapRetainedAfterSavepointUndo($writer, $key, $sql);
        $target = $joined ? 'ROLLBACK TO SAVEPOINT' : 'ROLLBACK AND NO CHAIN NO RELEASE';
        $relay = $this->relay($target, 'matched-arrival', $this->table, $key, $repeatableRead ? 'gap-blocked' : 'gap-open');
        $pdo = null;
        try {
            $pdo = $this->relayConnection($relay, isolation: $isolation);
            if ($joined) {
                self::assertTrue($pdo->beginTransaction());
                self::assertSame(1, $pdo->exec("INSERT INTO {$this->quotedParent()} (id, v) VALUES (11, 90)"));
            }
            $attempt = new PdoSafeMatchedMutationAttempt();
            self::assertFalse($attempt->run($pdo, $this->plan($key), 7, ['v' => 99], $ownership));
            self::assertSame(
                $repeatableRead ? 'INSERT TIMED OUT AFTER LOCKING READ' : 'ARRIVAL AFTER LOCKING READ',
                $relay->readLine(10.0),
            );
            self::assertSame($joined, $pdo->inTransaction());
            $this->assertReceipt(
                $attempt,
                Effect::NoMatch,
                $joined ? Transaction::HostActive : Transaction::RolledBack,
                $joined ? Disposition::HostActiveConfirmed : Disposition::IdleConfirmed,
            );

            self::assertSame($repeatableRead ? '' : '22', $this->value($key, 7));
            if ($retainedAfterUndo) {
                $error = self::failureOf(fn() => $writer->exec($sql));
                self::assertSame('HY000', self::sqlState($error));
                self::assertSame(1205, self::driverCode($error));
            } elseif ($repeatableRead) {
                self::assertSame(1, $writer->exec($sql));
            }
            if ($joined) {
                self::assertSame('90', $this->scalar($pdo, $marker));
                self::assertSame('', $this->scalar($this->observer, $marker));
                self::assertTrue($pdo->commit());
                self::assertSame('90', $this->scalar($this->observer, $marker));
            }
            if ($retainedAfterUndo) {
                self::assertSame(1, $writer->exec($sql));
            }
            self::assertSame('22', $this->value($key, 7));
        } finally {
            $pdo = null;
            $relay->stop();
        }
    }

    /**
     * Measures post-savepoint retention on the same engine and index. The
     * contract requires the pre-settlement gap but leaves later lock release
     * to InnoDB, so compare against real local undo without the package.
     */
    private function nativeGapRetainedAfterSavepointUndo(PDO $writer, string $key, string $insert): bool
    {
        $native = $this->eligibleConnection(isolation: 'REPEATABLE READ');
        self::assertTrue($native->beginTransaction());
        try {
            self::assertSame(1, $native->exec("INSERT INTO {$this->quotedParent()} (id, v) VALUES (11, 90)"));
            self::assertSame(0, $native->exec('SAVEPOINT gap_control'));
            $read = $native->prepare("SELECT `$key` FROM {$this->quotedTable()} WHERE `$key` = :key FOR UPDATE");
            self::assertInstanceOf(PDOStatement::class, $read);
            self::assertTrue($read->bindValue(':key', 7, PDO::PARAM_INT));
            self::assertTrue($read->execute());
            self::assertFalse($read->fetchColumn());
            self::assertSame('00000', $read->errorCode());
            self::assertTrue($read->closeCursor());
            self::assertSame(0, $native->exec('ROLLBACK TO SAVEPOINT gap_control'));
            self::assertSame(0, $native->exec('RELEASE SAVEPOINT gap_control'));

            try {
                self::assertSame(1, $writer->exec($insert));
            } catch (PDOException $error) {
                self::assertSame('HY000', self::sqlState($error));
                self::assertSame(1205, self::driverCode($error));

                return true;
            }
            self::assertSame(1, $writer->exec("DELETE FROM {$this->quotedTable()} WHERE `$key` = 7"));

            return false;
        } finally {
            self::assertTrue($native->rollBack());
        }
    }

    /** @return iterable<string, array{string, int, bool, string}> */
    public static function matchingCases(): iterable
    {
        foreach (['id', 'target_id'] as $key) {
            foreach (self::errorModes() as $modeName => [$mode]) {
                foreach ([false, true] as $foundRows) {
                    foreach (['READ COMMITTED', 'REPEATABLE READ'] as $isolation) {
                        yield $key . '/' . $modeName . '/' . (int) $foundRows . '/' . $isolation => [$key, $mode, $foundRows, $isolation];
                    }
                }
            }
        }
    }

    #[DataProvider('matchingCases')]
    public function testOwnedMatchCommitsChangedAndUnchangedRowsAcrossDriverCounts(
        string $key,
        int $mode,
        bool $foundRows,
        string $isolation,
    ): void {
        $this->seedExisting();
        $pdo = $this->eligibleConnection($mode, $foundRows, $isolation);
        $keyValue = $key === 'id' ? 7 : 8;
        // Measure FOUND_ROWS against a genuine no-op outside the absence race.
        self::assertSame((int) $foundRows, $pdo->exec("UPDATE {$this->quotedTable()} SET v = 20 WHERE {$key} = {$keyValue}"));
        foreach ([20, 25] as $value) {
            $attempt = new PdoSafeMatchedMutationAttempt();
            self::assertTrue($attempt->run($pdo, $this->plan($key), $keyValue, ['v' => $value], Ownership::Owned));
            $this->assertReceipt($attempt, Effect::Committed, Transaction::Committed, Disposition::IdleConfirmed);
            self::assertFalse($pdo->inTransaction());
            self::assertSame((string) $value, $this->value('id', 7));
            self::assertSame('21', $this->value('id', 8));
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function contendingChanges(): iterable
    {
        foreach (['id', 'target_id'] as $key) {
            yield $key . '/update' => [$key, false];
            yield $key . '/delete' => [$key, true];
        }
    }

    #[DataProvider('contendingChanges')]
    public function testRealLockWaitDeterminesTheOutcomeAfterAContendingWriterCommits(string $key, bool $delete): void
    {
        $this->seedExisting();
        $writer = $this->connect();
        self::assertTrue($writer->beginTransaction());
        $partner = null;
        try {
            $sql = $delete
                ? "DELETE FROM {$this->quotedTable()} WHERE id = 7"
                : "UPDATE {$this->quotedTable()} SET v = 24 WHERE id = 7";
            self::assertSame(1, $writer->exec($sql));
            $partner = PartnerProcess::start([
                PHP_BINARY,
                __DIR__ . '/SafeMatchedMutationPartner.php',
                $this->table,
                $key,
            ]);
            $ready = $partner->readLine(10.0);
            self::assertMatchesRegularExpression('/\AREADY [0-9]+\z/', $ready);
            $partner->writeLine('GO');
            $this->awaitLockingRead(substr($ready, strlen('READY ')));
            self::assertTrue($writer->commit());
            self::assertSame($delete ? 'NO MATCH' : 'MATCHED', $partner->readLine(10.0));
            self::assertSame($delete ? '' : '99', $this->value('id', 7));
            self::assertSame('21', $this->value('id', 8));
        } finally {
            if ($writer->inTransaction()) {
                $writer->rollBack();
            }
            $partner?->stop();
        }
    }

    public function testJoinHostRejectsAutocommitOffWithoutStartingThenAllowsExplicitHostWork(): void
    {
        $this->seedExisting();
        $pdo = $this->eligibleConnection();
        $pdo->exec('SET SESSION autocommit = 0');

        $denied = new PdoSafeMatchedMutationAttempt();
        try {
            $denied->run($pdo, $this->plan(), 8, ['v' => 99], Ownership::JoinHost);
            self::fail('JoinHost cannot open an implicit transaction.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertSame(Disposition::NoAccess, $denied->settlement()?->disposition);
            self::assertSame(Effect::NotRun, $denied->settlement()->operationOutcome);
        }
        self::assertFalse($pdo->inTransaction());
        self::assertSame('0', $this->scalar($pdo, 'SELECT @@autocommit'));
        self::assertFalse($pdo->inTransaction(), 'Reading a session constant must not implicitly start work.');
        self::assertSame('20', $this->value('id', 7));

        // Select the established Host path on a separately qualified connection.
        // The prior NO_ACCESS receipt grants no clearance to its connection.
        $pdo = $this->eligibleConnection();
        $pdo->exec('SET SESSION autocommit = 0');
        self::assertTrue($pdo->beginTransaction());
        try {
            $pdo->exec("INSERT INTO {$this->quotedTable()} (id, target_id, v) VALUES (9, 9, 90)");
            foreach ([24, 26] as $value) {
                $attempt = new PdoSafeMatchedMutationAttempt();
                self::assertTrue($attempt->run($pdo, $this->plan(), 8, ['v' => $value], Ownership::JoinHost));
                $this->assertReceipt($attempt, Effect::PendingHost, Transaction::HostActive, Disposition::HostActiveConfirmed);
                self::assertTrue($pdo->inTransaction());
                self::assertSame((string) $value, $this->valueOn($pdo, 'id', 7));
                self::assertSame('20', $this->value('id', 7));
                self::assertSame('', $this->value('id', 9));
            }
            self::assertTrue($pdo->commit());
            self::assertSame('26', $this->value('id', 7));
            self::assertSame('90', $this->value('id', 9));
            self::assertSame('0', $this->scalar($pdo, 'SELECT @@autocommit'));
        } finally {
            $pdo = null;
        }
    }

    /** @return iterable<string, array{string}> */
    public static function ineligibleSessionModes(): iterable
    {
        yield 'non-strict' => ["SET SESSION sql_mode = ''"];
        yield 'disabled foreign keys' => ['SET SESSION foreign_key_checks = 0'];
        yield 'disabled uniqueness checks' => ['SET SESSION unique_checks = 0'];
        yield 'read-only' => ['SET SESSION TRANSACTION READ ONLY'];
        yield 'serializable' => ['SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE'];
    }

    #[DataProvider('ineligibleSessionModes')]
    public function testIneligibleSessionDoesNotStartAnOwnedWindowOrWrite(string $setting): void
    {
        $this->seedExisting();
        $pdo = $this->eligibleConnection();
        self::assertNotFalse($pdo->exec($setting));
        $attempt = new PdoSafeMatchedMutationAttempt();
        try {
            $attempt->run($pdo, $this->plan('id'), 7, ['v' => 99], Ownership::Owned);
            self::fail('The session did not satisfy the published eligibility profile.');
        } catch (InvalidTransactionConfigurationException) {
            $this->assertReceipt($attempt, Effect::NotRun, Transaction::NotObserved, Disposition::NoAccess);
            self::assertSame(Stage::Admission, $attempt->settlement()?->failureStage);
            self::assertFalse($pdo->inTransaction());
            self::assertSame('20', $this->value('id', 7));
        }
    }

    /** @return iterable<string, array{int}> */
    public static function completionTypes(): iterable
    {
        yield 'CHAIN' => [1];
        yield 'RELEASE' => [2];
    }

    #[DataProvider('completionTypes')]
    public function testOwnedExplicitSettlementPreservesHostCompletionModeAndSession(int $completionType): void
    {
        $this->seedExisting();
        $pdo = $this->eligibleConnection();
        $pdo->exec("SET SESSION completion_type = {$completionType}");
        $originalId = $this->scalar($pdo, 'SELECT CONNECTION_ID()');
        $originalMode = $this->scalar($pdo, 'SELECT @@SESSION.completion_type');

        $match = new PdoSafeMatchedMutationAttempt();
        self::assertTrue($match->run($pdo, $this->plan('id'), 7, ['v' => 24], Ownership::Owned));
        $this->assertReceipt($match, Effect::Committed, Transaction::Committed, Disposition::IdleConfirmed);
        self::assertSame($originalId, $this->scalar($pdo, 'SELECT CONNECTION_ID()'));
        self::assertSame($originalMode, $this->scalar($pdo, 'SELECT @@SESSION.completion_type'));
        self::assertFalse($pdo->inTransaction());

        $absent = new PdoSafeMatchedMutationAttempt();
        self::assertFalse($absent->run($pdo, $this->plan('id'), 99, ['v' => 24], Ownership::Owned));
        $this->assertReceipt($absent, Effect::NoMatch, Transaction::RolledBack, Disposition::IdleConfirmed);
        self::assertSame($originalId, $this->scalar($pdo, 'SELECT CONNECTION_ID()'));
        self::assertSame($originalMode, $this->scalar($pdo, 'SELECT @@SESSION.completion_type'));
        self::assertFalse($pdo->inTransaction());
        self::assertSame('24', $this->value('id', 7));
    }

    /** @return iterable<string, array{int}> */
    public static function errorModes(): iterable
    {
        yield 'exception' => [PDO::ERRMODE_EXCEPTION];
        yield 'silent' => [PDO::ERRMODE_SILENT];
        yield 'warning' => [PDO::ERRMODE_WARNING];
    }

    #[DataProvider('errorModes')]
    public function testConstraintDiagnosticsRemainDistinctAndLocalUndoPreservesHostWork(int $mode): void
    {
        $this->seedExisting();
        // Measure the server's own FK diagnostic with the same native UPDATE.
        // MySQL can report either 1216 or 1452 for a missing referenced row.
        $control = $this->eligibleConnection();
        $reference = $control->prepare(sprintf(
            'UPDATE `%s`.%s SET `target_id` = :value0 WHERE `id` = :key',
            self::setting('DATABASE'),
            $this->quotedTable(),
        ));
        self::assertInstanceOf(PDOStatement::class, $reference);
        self::assertTrue($reference->bindValue(':value0', 999, PDO::PARAM_INT));
        self::assertTrue($reference->bindValue(':key', 7, PDO::PARAM_INT));
        $foreignKeyFailure = self::failureOf($reference->execute(...));
        $foreignKeyCode = self::driverCode($foreignKeyFailure);
        self::assertContains($foreignKeyCode, [1216, 1452]);
        self::assertSame('23000', self::sqlState($foreignKeyFailure));
        self::assertTrue($reference->closeCursor());

        $pdo = $this->eligibleConnection($mode);
        self::assertTrue($pdo->beginTransaction());
        $pdo->exec("INSERT INTO {$this->quotedTable()} (id, target_id, v) VALUES (9, 9, 90)");
        $warnings = 0;
        set_error_handler(static function (int $level) use (&$warnings): bool {
            self::assertSame(E_WARNING, $level);
            ++$warnings;

            return true;
        }, E_WARNING);
        try {
            foreach ([1062 => ['v' => 21], $foreignKeyCode => ['target_id' => 999]] as $code => $assignments) {
                $attempt = new PdoSafeMatchedMutationAttempt();
                try {
                    $attempt->run($pdo, $this->plan('id'), 7, $assignments, Ownership::JoinHost);
                    self::fail('Expected the constraint failure.');
                } catch (PDOException|MatchedMutationExecutionException $error) {
                    if ($mode === PDO::ERRMODE_EXCEPTION) {
                        self::assertInstanceOf(PDOException::class, $error);
                        self::assertSame($code, self::driverCode($error));
                        self::assertSame('23000', self::sqlState($error));
                    } else {
                        self::assertInstanceOf(MatchedMutationExecutionException::class, $error);
                        self::assertSame($code, $error->driverCode);
                        self::assertSame('23000', $error->sqlState);
                        self::assertSame(Stage::Update, $error->failureStage);
                    }
                    $this->assertReceipt($attempt, Effect::LocalUndone, Transaction::HostActive, Disposition::HostActiveConfirmed);
                    $receipt = $attempt->settlement();
                    self::assertNotNull($receipt);
                    self::assertSame($code, $receipt->driverCode);
                    self::assertSame('23000', $receipt->sqlState);
                    self::assertTrue($pdo->inTransaction());
                    self::assertSame('90', $this->valueOn($pdo, 'id', 9));
                    self::assertSame('', $this->value('id', 9));
                    self::assertSame('20', $this->value('id', 7));
                }
            }
            self::assertSame($mode === PDO::ERRMODE_WARNING ? 2 : 0, $warnings);
            self::assertTrue($pdo->rollBack());
            self::assertSame('', $this->value('id', 9));
        } finally {
            restore_error_handler();
            $pdo = null;
        }
    }

    public function testThrowingWarningHandlerKeepsItsIdentityAndCannotReenterTheClaim(): void
    {
        $this->seedExisting();
        $pdo = $this->eligibleConnection(PDO::ERRMODE_WARNING);
        $attempt = new PdoSafeMatchedMutationAttempt();
        $rival = new PdoSafeMatchedMutationAttempt();
        $original = new LogicException('The Host warning handler refused the driver operation.');
        $plan = $this->plan('id');
        $calls = 0;
        set_error_handler(static function () use ($pdo, $attempt, $rival, $original, $plan, &$calls): never {
            ++$calls;
            self::assertNull($attempt->settlement());
            try {
                $attempt->run($pdo, $plan, 7, ['v' => 45], Ownership::Owned);
                self::fail('A running attempt cannot reenter.');
            } catch (LogicException) {
                self::assertNull($attempt->settlement());
            }
            try {
                $rival->run($pdo, $plan, 7, ['v' => 46], Ownership::Owned);
                self::fail('A rival attempt cannot acquire the claimed PDO.');
            } catch (Throwable $failure) {
                self::assertNotInstanceOf(PDOException::class, $failure);
                self::assertSame(Disposition::NoAccess, $rival->settlement()?->disposition);
            }

            throw $original;
        }, E_WARNING);
        try {
            $attempt->run($pdo, $plan, 7, ['v' => 21], Ownership::Owned);
            self::fail('The warning handler threw.');
        } catch (LogicException $caught) {
            self::assertSame($original, $caught);
            $this->assertReceipt($attempt, Effect::RolledBack, Transaction::RolledBack, Disposition::IdleConfirmed);
            self::assertNull($attempt->settlement()?->driverCode, 'The Host throwable is not a manufactured PDO diagnostic.');
            self::assertSame(Stage::Update, $attempt->settlement()?->failureStage);
            self::assertSame(1, $calls);
            self::assertFalse($pdo->inTransaction());
            self::assertSame('20', $this->value('id', 7));
        } finally {
            restore_error_handler();
        }
    }

    public function testLifecycleProfileReentryIsRefusedWhileAnExternalLifecycleThrowableIsNeverReclassified(): void
    {
        $this->seedExisting();
        $pdo = $this->eligibleConnection(PDO::ERRMODE_WARNING);
        $attempt = PdoSafeMatchedMutationAttempt::withLifecycleFailures();
        $original = new TransactionLifecycleException('An external Host object of the same type.');
        $plan = $this->plan('id');
        $refusals = [];
        set_error_handler(static function () use ($pdo, $attempt, $original, $plan, &$refusals): never {
            self::assertNull($attempt->settlement(), 'The receipt is still unset while the call runs.');
            foreach ([
                static fn() => $attempt->run($pdo, $plan, 7, ['v' => 45], Ownership::Owned),
                static fn() => $attempt->runByIdentity($pdo, new SafeMatchedIdentityMutationPlan(self::setting('DATABASE'), 'matched_dummy', ['id' => MatchedMutationIdentityDomain::integer(1, 9)], ['v']), 7, ['v' => 46]),
            ] as $reentry) {
                try {
                    $reentry();
                    self::fail('A running attempt cannot reenter through either entry point.');
                } catch (Throwable $refusal) {
                    $refusals[] = $refusal::class;
                    self::assertNull($attempt->settlement());
                }
            }

            throw $original;
        }, E_WARNING);
        try {
            $attempt->run($pdo, $plan, 7, ['v' => 21], Ownership::Owned);
            self::fail('The warning handler threw.');
        } catch (TransactionLifecycleException $caught) {
            self::assertSame($original, $caught, 'Provenance is the origin of the throw, not the caught type.');
            self::assertSame([TransactionLifecycleException::class, TransactionLifecycleException::class], $refusals);
            $this->assertReceipt($attempt, Effect::RolledBack, Transaction::RolledBack, Disposition::IdleConfirmed);
            self::assertSame(Stage::Update, $attempt->settlement()?->failureStage);
            self::assertFalse($pdo->inTransaction());
        } finally {
            restore_error_handler();
        }
        $receipt = $attempt->settlement();
        try {
            $attempt->run($pdo, $plan, 7, ['v' => 22], Ownership::Owned);
            self::fail('The consumed attempt refuses.');
        } catch (TransactionLifecycleException $again) {
            self::assertNotSame($original, $again);
            self::assertSame($receipt, $attempt->settlement());
        }
    }

    public function testReadGuardRejectsTwoMatchingRowsBeforeExecutingAnUpdate(): void
    {
        $malformed = $this->createTable($this->observer, 'matched_bad_layout');
        $this->observer->exec("ALTER TABLE " . chr(96) . $malformed . chr(96) . " ADD bucket INT NOT NULL DEFAULT 8");
        $this->observer->exec("INSERT INTO " . chr(96) . $malformed . chr(96) . " (id, v) VALUES (1, 20), (2, 21)");
        $pdo = $this->eligibleConnection();
        $attempt = new PdoSafeMatchedMutationAttempt();
        try {
            $attempt->run(
                $pdo,
                new SafeMatchedMutationPlan(self::setting('DATABASE'), $malformed, 'bucket', ['v']),
                8,
                ['v' => 90],
                Ownership::Owned,
            );
            self::fail('The malformed schema matched two rows.');
        } catch (MatchedMutationExecutionException) {
            $this->assertReceipt($attempt, Effect::NoWrite, Transaction::RolledBack, Disposition::IdleConfirmed);
            self::assertSame(Stage::Read, $attempt->settlement()?->failureStage);
            self::assertSame([20, 21], $this->values($this->observer, $malformed));
        }
    }

    /** @return iterable<string, array{string, bool, Transaction, Effect}> */
    public static function commitAcknowledgements(): iterable
    {
        yield 'not forwarded' => ['before', false, Transaction::Unknown, Effect::Unknown];
        yield 'server accepted, reply lost' => ['after', true, Transaction::Unknown, Effect::Unknown];
        yield 'driver received acknowledgement, probe fails' => ['after-ack', true, Transaction::Committed, Effect::Committed];
    }

    #[DataProvider('commitAcknowledgements')]
    public function testOwnedCommitFailureDistinguishesWhatPdoActuallyAcknowledged(
        string $fault,
        bool $persisted,
        Transaction $transaction,
        Effect $effect,
    ): void {
        $this->seedExisting();
        $relay = $this->relay('COMMIT AND NO CHAIN NO RELEASE', $fault);
        $pdo = null;
        try {
            $pdo = $this->relayConnection($relay);
            $attempt = new PdoSafeMatchedMutationAttempt();
            $error = self::failureOf(fn() => $attempt->run($pdo, $this->plan('id'), 7, ['v' => 35], Ownership::Owned));
            self::assertNotSame(0, self::driverCode($error));
            $this->assertReceipt($attempt, $effect, $transaction, Disposition::DiscardRequired);
            self::assertSame($fault === 'after-ack' ? Stage::Confirmation : Stage::Commit, $attempt->settlement()?->failureStage);
            self::assertSame(match ($fault) {
                'before' => 'COMMAND NOT FORWARDED',
                'after' => 'SERVER OK WITHHELD',
                default => 'SERVER OK FORWARDED',
            }, $relay->readLine(10.0));

            // Reusing an already retired PDO must never reach its broken socket.
            $this->assertCannotReenroll($pdo);
            self::assertSame($persisted ? '35' : '20', $this->value('id', 7));
        } finally {
            $pdo = null;
            $relay->stop();
        }
    }

    public function testRealWaitTimeoutRetainsOrLosesHostWorkAccordingToServerPolicy(): void
    {
        $mode = $this->scalar($this->observer, 'SELECT @@GLOBAL.innodb_rollback_on_timeout');
        self::assertContains($mode, ['0', '1']);
        $expected = getenv('PHP_PERSISTENCE_IT_EXPECT_ROLLBACK_ON_TIMEOUT');
        if ($expected !== false) {
            self::assertSame($expected, $mode, 'The selected disposable server must actually use the requested rollback policy.');
        }
        $wholeRollback = $mode === '1';

        $this->seedExisting();
        $blocker = $this->connect();
        self::assertTrue($blocker->beginTransaction());
        $pinned = $blocker->query("SELECT id FROM {$this->quotedTable()} WHERE id = 7 FOR UPDATE");
        self::assertInstanceOf(PDOStatement::class, $pinned);
        self::assertNotFalse($pinned->fetchColumn());
        self::assertTrue($pinned->closeCursor());
        $relay = $wholeRollback ? $this->relay('ROLLBACK TO SAVEPOINT', 'matched-timeout', $this->table, 'id') : null;
        $pdo = null;
        try {
            $pdo = $relay === null ? $this->eligibleConnection() : $this->relayConnection($relay);
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
            self::assertTrue($pdo->beginTransaction());
            self::assertSame(1, $pdo->exec("INSERT INTO {$this->quotedTable()} (id, target_id, v) VALUES (9, 9, 90)"));
            self::assertSame('90', $this->valueOn($pdo, 'id', 9));
            self::assertSame('', $this->value('id', 9));
            $attempt = new PdoSafeMatchedMutationAttempt();
            $error = self::failureOf(fn() => $attempt->run($pdo, $this->plan('id'), 7, ['v' => 99], Ownership::JoinHost));
            self::assertSame('HY000', self::sqlState($error));
            self::assertSame(1205, self::driverCode($error));
            $receipt = $attempt->settlement();
            self::assertNotNull($receipt);
            self::assertSame('HY000', $receipt->sqlState);
            self::assertSame(1205, $receipt->driverCode);
            self::assertSame(Stage::Read, $receipt->failureStage);
            self::assertSame('', $this->value('id', 9));
            self::assertSame('20', $this->value('id', 7));
            if ($relay !== null) {
                $this->assertReceipt($attempt, Effect::NoWrite, Transaction::HostLost, Disposition::DiscardRequired);
                self::assertFalse($pdo->inTransaction());
                $this->assertCannotReenroll($pdo);
                $relay->writeLine('CHECK');
                self::assertSame('HOST LOSS CONFIRMED WITHOUT LATER SQL', $relay->readLine(10.0));
            } else {
                $this->assertReceipt($attempt, Effect::NoWrite, Transaction::HostActive, Disposition::HostActiveConfirmed);
                self::assertTrue($pdo->inTransaction());
                self::assertSame('90', $this->valueOn($pdo, 'id', 9));
                self::assertTrue($pdo->commit());
                self::assertFalse($pdo->inTransaction());
            }
            self::assertSame($wholeRollback ? '' : '90', $this->value('id', 9));
            self::assertSame('20', $this->value('id', 7));
        } finally {
            unset($error);
            $pdo = null;
            $relay?->stop();
            self::assertTrue($blocker->rollBack());
        }
    }

    public function testOlderSnapshotCannotYieldFalseSuccessAfterEngineEndsTheHostTransaction(): void
    {
        $this->seedExisting();
        $pdo = $this->eligibleConnection(isolation: 'REPEATABLE READ');
        $mariaDb = self::engine() === 'mariadb';
        if ($mariaDb) {
            $pdo->exec('SET SESSION innodb_snapshot_isolation = ON');
        }
        self::assertTrue($pdo->beginTransaction());
        try {
            self::assertSame('20', $this->valueOn($pdo, 'id', 7));
            $pdo->exec("INSERT INTO {$this->quotedTable()} (id, target_id, v) VALUES (9, 9, 90)");
            self::assertSame(1, $this->observer->exec("UPDATE {$this->quotedTable()} SET v = 22 WHERE id = 7"));
            $attempt = new PdoSafeMatchedMutationAttempt();
            if ($mariaDb) {
                $error = self::failureOf(fn() => $attempt->run($pdo, $this->plan('id'), 7, ['v' => 25], Ownership::JoinHost));
                self::assertSame(1020, self::driverCode($error));
                $this->assertReceipt($attempt, Effect::NoWrite, Transaction::HostLost, Disposition::DiscardRequired);
                $this->assertCannotReenroll($pdo);
                self::assertSame('', $this->value('id', 9));
                self::assertSame('22', $this->value('id', 7));

                return;
            }

            self::assertTrue($attempt->run($pdo, $this->plan('id'), 7, ['v' => 25], Ownership::JoinHost));
            $this->assertReceipt($attempt, Effect::PendingHost, Transaction::HostActive, Disposition::HostActiveConfirmed);
            self::assertSame('22', $this->value('id', 7));
            self::assertTrue($pdo->commit());
            self::assertSame('25', $this->value('id', 7));
            self::assertSame('90', $this->value('id', 9));
        } finally {
            // Dropping the fixture's reference is not recovery SQL on a
            // retired session, and the independent observer proves effects.
            $pdo = null;
        }
    }

    private function assertCannotReenroll(PDO $pdo): void
    {
        $rival = new PdoSafeMatchedMutationAttempt();
        try {
            $rival->run($pdo, $this->plan('id'), 7, ['v' => 99], Ownership::Owned);
            self::fail('The original operation retired this connection.');
        } catch (Throwable $failure) {
            self::assertNotInstanceOf(PDOException::class, $failure);
            $receipt = $rival->settlement();
            self::assertNotNull($receipt);
            self::assertSame(Effect::NotRun, $receipt->operationOutcome);
            self::assertSame(Disposition::NoAccess, $receipt->disposition);
        }
    }

    private function awaitLockingRead(string $connectionId): void
    {
        $deadline = hrtime(true) + 8_000_000_000;
        do {
            $active = $this->observer->query('SHOW FULL PROCESSLIST');
            self::assertInstanceOf(PDOStatement::class, $active);
            /** @var list<array<string, mixed>> $rows */
            $rows = $active->fetchAll(PDO::FETCH_ASSOC);
            self::assertTrue($active->closeCursor());
            foreach ($rows as $row) {
                $id = $row['Id'] ?? null;
                $sql = $row['Info'] ?? null;
                if (is_scalar($id) && (string) $id === $connectionId && is_string($sql)
                    && str_contains($sql, $this->quotedTable()) && str_ends_with($sql, 'FOR UPDATE')) {
                    return;
                }
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        self::fail('The worker never reached its locking read while the competing write was held.');
    }

    private function seedExisting(): void
    {
        $this->observer->exec("INSERT INTO {$this->quotedTable()} (id, target_id, v) VALUES (7, 8, 20), (8, 7, 21)");
    }

    private function plan(string $key = 'target_id'): SafeMatchedMutationPlan
    {
        return new SafeMatchedMutationPlan(
            self::setting('DATABASE'),
            $this->table,
            $key,
            $key === 'id' ? ['v', 'target_id'] : ['v'],
        );
    }

    private function value(string $key, int $id): string
    {
        return $this->valueOn($this->observer, $key, $id);
    }

    private function valueOn(PDO $pdo, string $key, int $id): string
    {
        return $this->scalar($pdo, "SELECT v FROM {$this->quotedTable()} WHERE {$key} = {$id}");
    }

    private function quotedTable(): string
    {
        return chr(96) . $this->table . chr(96);
    }

    private function quotedParent(): string
    {
        return chr(96) . $this->parent . chr(96);
    }

    private function eligibleConnection(
        int $errorMode = PDO::ERRMODE_EXCEPTION,
        bool $foundRows = false,
        string $isolation = 'READ COMMITTED',
        ?string $relayPort = null,
    ): PDO {
        // Eligible connections are deliberately not registered with the base
        // cleanup: it would issue rollback on retired or killed connections.
        $dsn = 'mysql:host=' . ($relayPort === null ? self::setting('HOST') : '127.0.0.1')
            . ';port=' . ($relayPort ?? self::setting('PORT')) . ';dbname=' . self::setting('DATABASE');
        $pdo = new PDO($dsn, self::setting('USER'), self::setting('PASSWORD'), [
            PDO::ATTR_ERRMODE => $errorMode,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_TIMEOUT => 10,
            Mysql::ATTR_FOUND_ROWS => $foundRows,
            Mysql::ATTR_MULTI_STATEMENTS => false,
            Mysql::ATTR_USE_BUFFERED_QUERY => true,
        ]);
        $pdo->exec("SET SESSION TRANSACTION ISOLATION LEVEL {$isolation}");
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");

        return $pdo;
    }

    private function relay(string $target, string $stage, string ...$args): PartnerProcess
    {
        return PartnerProcess::start([
            PHP_BINARY,
            dirname(__DIR__) . '/Support/SnapshotEndResponseProxy.php',
            $target,
            $stage,
            ...array_values($args),
        ]);
    }

    private function relayConnection(
        PartnerProcess $relay,
        bool $foundRows = false,
        string $isolation = 'READ COMMITTED',
    ): PDO {
        $ready = $relay->readLine(10.0);
        self::assertMatchesRegularExpression('/\AREADY 127\.0\.0\.1:[0-9]+\z/', $ready);
        $port = substr($ready, strlen('READY 127.0.0.1:'));

        return $this->eligibleConnection(foundRows: $foundRows, isolation: $isolation, relayPort: $port);
    }

    private function assertReceipt(PdoSafeMatchedMutationAttempt $attempt, Effect $effect, Transaction $transaction, Disposition $disposition): void
    {
        $receipt = $attempt->settlement();
        self::assertNotNull($receipt);
        self::assertSame($effect, $receipt->operationOutcome);
        self::assertSame($transaction, $receipt->transactionOutcome);
        self::assertSame($disposition, $receipt->disposition);
    }
}
