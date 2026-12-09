<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use RuntimeException;

/** A test-only stand-in for an operation's exact first Throwable. Test-only. */
final class DuplicateFirst extends RuntimeException {}
