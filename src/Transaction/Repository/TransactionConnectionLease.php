<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

/**
 * Opaque identity of one operation's exclusive hold on a connection. It carries no connection, owner or
 * failure reference, so the registry that stores it never keeps those alive. Only its holder and the
 * registry compare it.
 *
 * @internal
 */
final class TransactionConnectionLease {}
