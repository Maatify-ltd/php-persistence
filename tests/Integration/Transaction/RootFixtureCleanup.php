<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Fixture cleanup of the bound root integration tests (#132 S1-U3, F142-06). A fixture table is dropped only after the
 * observer positively read that every server session the fixture opened has ended, each read with an acknowledged
 * cursor release; anything else leaves the table to the disposable database and sends no DDL, because a session whose
 * end is not proven may still hold locks. Cleanup never throws, so it can neither hide a test's own failure nor skip
 * the parent cleanup.
 */
final class RootFixtureCleanup
{
    public const DROPPED = 'dropped';
    public const LEFT_UNPROVEN = 'left: a session is not proven ended';
    public const LEFT_FAILED = 'left: the cleanup failed';

    private const SESSION = '/\A[1-9][0-9]*\z/';
    private const COUNT = '/\A(?:0|[1-9][0-9]*)\z/';

    /**
     * The exact server session of a fixture connection, read under the Host's own authority with an acknowledged
     * cursor release. A failed or malformed read is an error: a session that cannot be recorded must not be used.
     */
    public static function register(PDO $pdo): string
    {
        $value = self::read($pdo, 'SELECT CONNECTION_ID()');
        if ($value === null || preg_match(self::SESSION, $value) !== 1) {
            throw new RuntimeException('The fixture connection session identity could not be recorded.');
        }

        return $value;
    }

    /**
     * @param list<string> $sessions Server sessions of the fixture's connections, exactly as recorded.
     * @param bool $registered False when any opened connection's session could not be recorded: nothing is proven then.
     * @param int $polls A number of observations, not a duration: no wall-clock bound is claimed.
     * @param int $pauseMicroseconds Pause between two observations.
     */
    public static function dropWhenEnded(PDO $observer, string $table, array $sessions, bool $registered = true, int $polls = 30, int $pauseMicroseconds = 100_000): string
    {
        if (! $registered) {
            return self::LEFT_UNPROVEN;
        }
        try {
            foreach ($sessions as $session) {
                if (preg_match(self::SESSION, $session) !== 1 || ! self::ended($observer, $session, $polls, $pauseMicroseconds)) {
                    return self::LEFT_UNPROVEN;
                }
            }

            return $observer->exec('DROP TABLE `' . $table . '`') === false ? self::LEFT_FAILED : self::DROPPED;
        } catch (Throwable) {
            return self::LEFT_FAILED;
        }
    }

    /** Whether the observer positively read a canonical zero for the session. Anything else is no proof. */
    private static function ended(PDO $observer, string $session, int $polls, int $pauseMicroseconds): bool
    {
        for ($attempt = 0; $attempt < $polls; ++$attempt) {
            gc_collect_cycles();
            $count = self::read($observer, 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ' . $session);
            if ($count === null || preg_match(self::COUNT, $count) !== 1) {
                return false;
            }
            if ($count === '0') {
                return true;
            }
            if ($pauseMicroseconds > 0) {
                usleep($pauseMicroseconds);
            }
        }

        return false;
    }

    /** One scalar read whose cursor release was acknowledged, or null for any failure, throw or missing value. */
    private static function read(PDO $pdo, string $sql): ?string
    {
        try {
            $statement = $pdo->query($sql);
            if ($statement === false) {
                return null;
            }
            $value = $statement->fetchColumn();
            if ($statement->closeCursor() !== true || (! is_string($value) && ! is_int($value))) {
                return null;
            }

            return (string) $value;
        } catch (Throwable) {
            return null;
        }
    }
}
