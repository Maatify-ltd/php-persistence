<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Support;

use RuntimeException;

/**
 * Test-only relay state for a real lock wait timeout (1205) on a Host-owned
 * connection. After that timeout the library may confirm the same session
 * with exactly two read-only probe queries and nothing else, until the Host
 * observes the connection retirement.
 *
 * The fence inspects the relayed protocol commands: a statement close is
 * allowed because it performs no SQL; a prepare is allowed only for the next
 * expected probe text; an execute is allowed only for the id the server
 * returned for that prepared probe. Any other SQL or driver command throws.
 * observeResponse() checks only that the server's prepare reply has the shape of
 * a successful prepare and reads the id from it. It does not look at the reply
 * to an execute and does not decide the outcome of any confirmation.
 * complete() counts accepted execute dispatches: it is true once the two
 * expected probe executions were let through, not once they succeeded or once
 * the library accepted their results. The fence is a restriction on what may be
 * relayed and never grants authorization. It does not model the server and
 * makes no claim beyond these limits.
 */
final class MatchedTimeoutRelayFence
{
    private const string SESSION_PROBE = 'SELECT CONNECTION_ID(), @@SESSION.autocommit, VERSION(), @@SESSION.sql_mode, '
        . '@@SESSION.foreign_key_checks, @@SESSION.unique_checks';

    private int $executedProbes = 0;

    private bool $preparing = false;

    private ?string $probeId = null;

    public function acceptCommand(string $payload): void
    {
        if (str_starts_with($payload, "\x19")) {
            return; // Native statement close performs no SQL.
        }
        if ($this->probeId !== null && str_starts_with($payload, "\x17" . $this->probeId)) {
            $this->probeId = null;
            ++$this->executedProbes;

            return;
        }

        $probeSql = match ($this->executedProbes) {
            0 => [self::SESSION_PROBE],
            1 => [
                'SELECT @@SESSION.tx_isolation, @@SESSION.tx_read_only',
                'SELECT @@SESSION.transaction_isolation, @@SESSION.transaction_read_only',
            ],
            default => [],
        };
        if ($this->probeId !== null || $this->preparing || !str_starts_with($payload, "\x16")
            || !in_array(substr($payload, 1), $probeSql, true)) {
            throw new RuntimeException('Unexpected SQL or driver command after the real Host timeout.');
        }
        $this->preparing = true;
    }

    public function observeResponse(string $payload): void
    {
        if (!$this->preparing) {
            return;
        }
        if (!str_starts_with($payload, "\x00") || strlen($payload) < 5) {
            throw new RuntimeException('The real server did not prepare the timeout confirmation query.');
        }
        $this->probeId = substr($payload, 1, 4);
        $this->preparing = false;
    }

    public function complete(): bool
    {
        return $this->executedProbes === 2;
    }
}
