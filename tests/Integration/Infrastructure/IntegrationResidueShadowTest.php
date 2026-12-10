<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Infrastructure;

use Maatify\PhpPersistence\Tooling\IntegrationResidueShadow;
use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\TestWith;
use SensitiveParameter;

use function finishIntegrationResidueCheck;
use function readTransactionResidue;

require_once dirname(__DIR__, 3) . '/scripts/integration-support.php';

/**
 * @phpstan-import-type Residue from IntegrationResidueShadow
 * @phpstan-import-type Binding from IntegrationResidueShadow
 * @phpstan-import-type Result from IntegrationResidueShadow
 * @phpstan-import-type ObservedEvent from IntegrationResidueShadow
 */
final class IntegrationResidueShadowTest extends IntegrationTestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testServerControlsKeepOriginalGate(bool $commit): void
    {
        $this->exerciseServerControls($commit);

        // This fixture deliberately reads the transaction cache with live actors.
        // All its sessions and instrumentation have been released now. No
        // other test runs in parallel with this fixture on this service.
        $deadline = hrtime(true) + 200_000_000;
        while (($left = $deadline - hrtime(true)) > 0) {
            time_nanosleep(0, $left);
        }
    }

    /**
     * Drives the diagnostic residue shadow against real server controls with a
     * committed or rolled-back writer. Most classifications are checked with
     * assertOriginalGate() to show that the shadow does not relax the strict
     * residue gate, but not all of them are: the otherActive observation and the
     * disabled-instrumentation observation assert their own state or reason only
     * and do not call assertOriginalGate().
     *
     * The shadow is diagnostic only. The fixture temporarily enables
     * performance_schema transaction instrumentation (MySQL only) and uses
     * separate actors: an observer with admin rights, a writer that owns an open
     * transaction, a read-only reader and a contender that makes a real lock
     * wait.
     *
     * Cleanup is attempted, not guaranteed, in nested finally blocks. The outer
     * block tries to roll back the owner and the reader when each is still in a
     * transaction; a failure on the first can stop the loop before the second is
     * tried. The inner block then restores the instrumentation settings and
     * drops the fixture table, and a failure of the restore can prevent the drop.
     * So nothing here promises that every session was rolled back or the settings
     * restored when a cleanup step itself fails. The engine profile that cannot
     * be qualified returns early after the unqualified shadow and gate checks.
     */
    private function exerciseServerControls(bool $commit): void
    {
        $observer = $this->session('root', self::setting('ADMIN_PASSWORD'));
        $this->requireQualifiedCacheProfile($observer);
        $owner = $this->session(self::setting('USER'), self::setting('PASSWORD'));
        $reader = $this->session(self::setting('USER'), self::setting('PASSWORD'));
        $contender = $this->session(self::setting('USER'), self::setting('PASSWORD'));
        $table = $this->createTable($contender, 'shadow');
        $contender->exec("INSERT INTO `$table` VALUES (1, 0)");
        $contender->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $process = (int) $this->scalar($owner, 'SELECT CONNECTION_ID()');
        $readerProcess = (int) $this->scalar($reader, 'SELECT CONNECTION_ID()');
        $contenderProcess = (int) $this->scalar($contender, 'SELECT CONNECTION_ID()');
        $instrumentation = self::engine() === 'mysql' ? $this->transactionEventSettings($observer) : null;

        try {
            if ($instrumentation !== null) {
                $observer->exec("UPDATE performance_schema.setup_instruments SET ENABLED='YES' WHERE NAME='transaction'");
                $observer->exec("UPDATE performance_schema.setup_consumers SET ENABLED='YES'"
                    . " WHERE NAME IN ('global_instrumentation','thread_instrumentation','events_transactions_current')");
            }
            self::assertTrue($owner->beginTransaction());
            self::assertSame(1, $owner->exec("UPDATE `$table` SET v=1 WHERE id=1"));
            if ($instrumentation !== null) {
                $reader->exec('START TRANSACTION READ ONLY');
                self::assertSame('0', $this->scalar($reader, "SELECT v FROM `$table` WHERE id=1"));
                $this->expectLockFailure($contender, $table, ' NOWAIT', 3572);
            }

            // A real one-second lock wait also separates this observation from
            // any INNODB_TRX snapshot read by the preceding suite pass.
            $this->expectLockFailure($contender, $table, '', 1205);
            $rows = readTransactionResidue($observer);
            $row = $this->ownedRow($rows, $process);

            if ($instrumentation === null) {
                $shadow = IntegrationResidueShadow::observe($observer, self::engine(), [$row]);
                self::assertSame('ENGINE_PROFILE_UNQUALIFIED', $shadow['transactions'][0]['reason']);
                $this->assertOriginalGate($shadow, [$row], 'UNKNOWN');
                self::assertTrue($commit ? $owner->commit() : $owner->rollBack());
                $this->assertWriterEnded($contender, $table, $commit);

                return;
            }

            $readerRow = $this->ownedRow($rows, $readerProcess);
            $writerBinding = $this->binding($observer, $row);
            $readerBinding = $this->binding($observer, $readerRow);
            $writerLocks = $this->controlledLocks($observer, [$writerBinding['thread']]);
            self::assertContains($table, array_column($writerLocks, 'OBJECT_NAME'), 'The active writer holds a fixture lock.');
            self::assertSame([], $this->controlledLocks($observer, [$readerBinding['thread']]), 'The reader owns no locks, even while the writer holds them.');

            $live = IntegrationResidueShadow::observe($observer, 'mysql', [$row, $readerRow]);
            self::assertSame(['LIVE', 'UNKNOWN'], array_column($live['transactions'], 'state'));
            $this->assertOriginalGate($live, [$row, $readerRow], 'LIVE');
            $readOnly = IntegrationResidueShadow::observe($observer, 'mysql', [$readerRow], [$readerProcess => $readerBinding]);
            $this->assertOriginalGate($readOnly, [$readerRow], 'LIVE');

            self::assertTrue($commit ? $owner->commit() : $owner->rollBack());
            $this->assertWriterEnded($contender, $table, $commit);
            $writerBinding['endAcknowledged'] = true;
            $writerBinding['independentlyChecked'] = true;
            $bindings = [$process => $writerBinding];
            $otherActive = IntegrationResidueShadow::observe($observer, 'mysql', [$row], $bindings);
            self::assertSame('UNKNOWN', $otherActive['state']);
            self::assertTrue($reader->rollBack());

            // The controlled proof uses the same three actors for events
            // and locks. The global observer and residue gate keep their scope.
            $participants = [$process, $readerProcess, $contenderProcess];
            $before = $this->controlledEvents($observer, $participants);
            $locks = $this->controlledLocks($observer, array_column($before, 'thread'));
            $after = $this->controlledEvents($observer, $participants);
            self::assertSame([], $locks, 'A controlled participant still owns a lock after settlement.');
            // Supply the real pre-end row so timing of the cache refresh does
            // not decide whether the test reaches the failing residue gate.
            $stale = IntegrationResidueShadow::classify([$row], $before, $after, $locks, [], $bindings);
            $this->assertOriginalGate($stale, [$row], 'STALE_CONFIRMED');
            $unbound = IntegrationResidueShadow::observe($observer, 'mysql', [$row]);
            $this->assertOriginalGate($unbound, [$row], 'UNKNOWN');

            $limited = IntegrationResidueShadow::observe($contender, 'mysql', [$row], $bindings);
            self::assertSame('OBSERVATION_UNAVAILABLE', $limited['transactions'][0]['reason']);
            $this->assertOriginalGate($limited, [$row], 'UNKNOWN');

            self::assertTrue($owner->beginTransaction());
            self::assertSame($commit ? '1' : '0', $this->scalar($owner, "SELECT v FROM `$table` WHERE id=1"));
            $reused = IntegrationResidueShadow::observe($observer, 'mysql', [$row], $bindings);
            self::assertSame('BOUND_EVENT_CHANGED', $reused['transactions'][0]['reason']);
            $this->assertOriginalGate($reused, [$row], 'UNKNOWN');
            self::assertTrue($owner->rollBack());
            $owner = null;
            $disconnected = IntegrationResidueShadow::observe($observer, 'mysql', [$row], $bindings);
            $this->assertOriginalGate($disconnected, [$row], 'UNKNOWN');

            $observer->exec("UPDATE performance_schema.setup_consumers SET ENABLED='NO' WHERE NAME='events_transactions_current'");
            $disabled = IntegrationResidueShadow::observe($observer, 'mysql', [$row], $bindings);
            self::assertSame('TRANSACTION_INSTRUMENTATION_UNAVAILABLE', $disabled['transactions'][0]['reason']);
        } finally {
            try {
                foreach ([$owner, $reader] as $session) {
                    if ($session?->inTransaction()) {
                        self::assertTrue($session->rollBack(), 'Failed to roll back a fixture session.');
                    }
                }
            } finally {
                if ($instrumentation !== null) {
                    $this->restoreTransactionEvents($observer, $instrumentation);
                }
                $contender->exec('SET SESSION lock_wait_timeout = 2');
                self::assertNotFalse($contender->exec("DROP TABLE `$table`"));
            }
        }
    }

    private function requireQualifiedCacheProfile(PDO $observer): void
    {
        $pattern = match (self::setting('CELL')) {
            'mysql-8.0.16' => '/^8\.0\.16$/D',
            'mysql-8.4.13' => '/^8\.4\.13$/D',
            'mysql-9.7.4' => '/^9\.7\.4$/D',
            'mariadb-10.11.19' => '/^10\.11\.19-MariaDB(?:-[a-z0-9]+)*$/D',
            'mariadb-11.4.13' => '/^11\.4\.13-MariaDB(?:-[a-z0-9]+)*$/D',
            'mariadb-11.8.9' => '/^11\.8\.9-MariaDB(?:-[a-z0-9]+)*$/D',
            'mariadb-12.3.3' => '/^12\.3\.3-MariaDB(?:-[a-z0-9]+)*$/D',
            default => self::fail('The fixture has no qualified cache interval for this database profile.'),
        };
        self::assertMatchesRegularExpression($pattern, $this->scalar($observer, 'SELECT VERSION()'));
    }

    private function assertWriterEnded(PDO $contender, string $table, bool $commit): void
    {
        self::assertTrue($contender->beginTransaction());
        try {
            self::assertSame($commit ? '1' : '0', $this->scalar($contender, "SELECT v FROM `$table` WHERE id=1 FOR UPDATE"));
        } finally {
            self::assertTrue($contender->rollBack());
        }
    }

    private function expectLockFailure(PDO $contender, string $table, string $suffix, int $expected): void
    {
        self::assertTrue($contender->beginTransaction());
        try {
            $failure = self::failureOf(fn() => $this->scalar($contender, "SELECT v FROM `$table` WHERE id=1 FOR UPDATE" . $suffix));
            self::assertSame($expected, self::driverCode($failure));
        } finally {
            self::assertTrue($contender->rollBack());
        }
    }

    /**
     * @param list<Residue> $rows
     * @return Residue
     */
    private function ownedRow(array $rows, int $process): array
    {
        foreach ($rows as $row) {
            if ($row['thread'] === $process) {
                return $row;
            }
        }
        self::fail('Missing controlled participant in the InnoDB observation.');
    }

    /**
     * @param Residue $row
     * @return Binding
     */
    private function binding(PDO $observer, array $row): array
    {
        $thread = $this->scalar($observer, 'SELECT THREAD_ID FROM performance_schema.threads WHERE PROCESSLIST_ID=' . $row['thread']);
        self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', $thread);
        $event = $this->scalar($observer, "SELECT EVENT_ID FROM performance_schema.events_transactions_current WHERE STATE='ACTIVE' AND THREAD_ID=" . $thread);
        self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', $event);

        // Only the fixture controls this session and its single active event.
        return [
            'transaction' => $row['id'],
            'started' => $row['started'],
            'thread' => $thread,
            'event' => $event,
            'endAcknowledged' => false,
            'independentlyChecked' => false,
        ];
    }

    /**
     * @param list<int> $participants
     * @return array<int, ObservedEvent>
     */
    private function controlledEvents(PDO $observer, array $participants): array
    {
        $statement = $observer->query('SELECT t.PROCESSLIST_ID, t.THREAD_ID, t.INSTRUMENTED, e.EVENT_ID, e.STATE, e.END_EVENT_ID'
            . ' FROM performance_schema.threads t JOIN performance_schema.events_transactions_current e ON e.THREAD_ID=t.THREAD_ID'
            . ' WHERE t.PROCESSLIST_ID IN (' . implode(',', $participants) . ') ORDER BY t.PROCESSLIST_ID');
        self::assertNotFalse($statement);
        $events = [];
        try {
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                self::assertIsNumeric($row['PROCESSLIST_ID']);
                self::assertIsNumeric($row['THREAD_ID']);
                self::assertIsNumeric($row['EVENT_ID']);
                self::assertIsNumeric($row['END_EVENT_ID']);
                self::assertIsString($row['STATE']);
                self::assertContains($row['STATE'], ['COMMITTED', 'ROLLED BACK']);
                self::assertSame('YES', $row['INSTRUMENTED']);
                $events[(int) $row['PROCESSLIST_ID']] = [
                    'thread' => (string) $row['THREAD_ID'],
                    'instrumented' => true,
                    'event' => (string) $row['EVENT_ID'],
                    'state' => $row['STATE'],
                    'end' => (string) $row['END_EVENT_ID'],
                ];
            }
        } finally {
            $statement->closeCursor();
        }
        self::assertCount(count($participants), $events);

        return $events;
    }

    /**
     * Samples locks for exactly the selected fixture threads. The bounded
     * failure evidence identifies locks without recording row data.
     *
     * @param list<string> $threads
     * @return list<array<string, mixed>>
     */
    private function controlledLocks(PDO $observer, array $threads): array
    {
        self::assertNotEmpty($threads);
        self::assertCount(count($threads), array_unique($threads));
        foreach ($threads as $thread) {
            self::assertMatchesRegularExpression('/\A[1-9][0-9]*\z/', $thread);
        }
        $parameters = implode(', ', array_fill(0, count($threads), 'CAST(? AS UNSIGNED)'));
        $statement = $observer->prepare(
            'SELECT THREAD_ID, ENGINE_TRANSACTION_ID, SHA2(ENGINE_LOCK_ID, 256) AS LOCK_ID_SHA256,'
                . ' OBJECT_SCHEMA, OBJECT_NAME, INDEX_NAME, LOCK_TYPE, LOCK_MODE, LOCK_STATUS'
                . " FROM performance_schema.data_locks WHERE THREAD_ID IN ($parameters)"
                . ' ORDER BY THREAD_ID, ENGINE_LOCK_ID LIMIT 10',
        );
        self::assertInstanceOf(PDOStatement::class, $statement);
        try {
            self::assertTrue($statement->execute($threads));

            $locks = [];
            while (($lock = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $locks[] = $lock;
            }

            return $locks;
        } finally {
            self::assertTrue($statement->closeCursor());
        }
    }

    /** @return array{instrument: string, consumers: array<string, string>} */
    private function transactionEventSettings(PDO $observer): array
    {
        $instrument = $this->scalar($observer, "SELECT ENABLED FROM performance_schema.setup_instruments WHERE NAME='transaction'");
        self::assertContains($instrument, ['YES', 'NO']);
        $consumers = [];
        foreach (['global_instrumentation', 'thread_instrumentation', 'events_transactions_current'] as $consumer) {
            $value = $this->scalar($observer, "SELECT ENABLED FROM performance_schema.setup_consumers WHERE NAME='$consumer'");
            self::assertContains($value, ['YES', 'NO']);
            $consumers[$consumer] = $value;
        }
        return ['instrument' => $instrument, 'consumers' => $consumers];
    }

    /** @param array{instrument: string, consumers: array<string, string>} $settings */
    private function restoreTransactionEvents(PDO $observer, array $settings): void
    {
        $observer->exec("UPDATE performance_schema.setup_instruments SET ENABLED='" . $settings['instrument'] . "' WHERE NAME='transaction'");
        foreach ($settings['consumers'] as $consumer => $value) {
            $observer->exec("UPDATE performance_schema.setup_consumers SET ENABLED='$value' WHERE NAME='$consumer'");
        }
    }

    /**
     * @param Result $shadow
     * @param list<Residue> $rows
     */
    private function assertOriginalGate(array $shadow, array $rows, string $expected): void
    {
        $lines = [];
        $status = finishIntegrationResidueCheck(
            1,
            0,
            $rows,
            static fn(): array => $shadow,
            static function (string $line, bool $error) use (&$lines): void {
                $lines[] = $line;
            },
        );
        self::assertSame($expected, $shadow['state']);
        self::assertSame(1, $status);
        self::assertSame('RESIDUE-CHECK pass=1 tables=0 openTransactions=' . count($rows), $lines[0]);
        self::assertStringContainsString('"state":"' . $expected . '"', $lines[1]);
    }

    private function session(string $user, #[SensitiveParameter] string $password): PDO
    {
        return new PDO(
            'mysql:host=' . self::setting('HOST') . ';port=' . self::setting('PORT') . ';dbname=' . self::setting('DATABASE'),
            $user,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }
}
