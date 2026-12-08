<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use PDO;
use Throwable;

/**
 * Fixture cleanup of the bound root integration tests (#132 S1-U3, F142-06). A fixture table is dropped only after the
 * observer positively read that every server session the fixture opened has ended; anything else leaves the table to
 * the disposable database and sends no DDL, because a session whose end is not proven may still hold locks. It never
 * throws, so it can neither hide a test's own failure nor skip the parent cleanup.
 */
final class RootFixtureCleanup
{
    public const DROPPED = 'dropped';
    public const LEFT_UNPROVEN = 'left: a session is not proven ended';
    public const LEFT_FAILED = 'left: the cleanup failed';

    /**
     * @param list<string> $sessions Server sessions of the fixture's connections, read under the Host's own authority.
     * @param int $polls A number of observations, not a duration: no wall-clock bound is claimed.
     * @param int $pauseMicroseconds Pause between two observations.
     */
    public static function dropWhenEnded(PDO $observer, string $table, array $sessions, int $polls = 30, int $pauseMicroseconds = 100_000): string
    {
        try {
            foreach ($sessions as $session) {
                if (! self::ended($observer, $session, $polls, $pauseMicroseconds)) {
                    return self::LEFT_UNPROVEN;
                }
            }
            $observer->exec('DROP TABLE `' . $table . '`');

            return self::DROPPED;
        } catch (Throwable) {
            return self::LEFT_FAILED;
        }
    }

    /** Whether the observer positively read that the server ended the session. A failed or missing read is no proof. */
    private static function ended(PDO $observer, string $session, int $polls, int $pauseMicroseconds): bool
    {
        for ($attempt = 0; $attempt < $polls; ++$attempt) {
            gc_collect_cycles();
            try {
                $statement = $observer->query('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ' . (int) $session);
                $count = $statement === false ? null : $statement->fetchColumn();
            } catch (Throwable) {
                return false;
            }
            if ($count === false || $count === null) {
                return false;
            }
            if ((string) $count === '0') {
                return true;
            }
            if ($pauseMicroseconds > 0) {
                usleep($pauseMicroseconds);
            }
        }

        return false;
    }
}
