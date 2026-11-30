<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Support\Pagination;

use PDOException;
use PDOStatement;

/**
 * Synthetic seam on the real tracked read path: a native statement whose
 * closeCursor() fails only for SQL containing the configured marker, by
 * returning false or by throwing a driver-shaped error. Every close call is
 * counted so a test can prove that a failed release is never retried.
 */
final class PageReadSelectiveCloseStatement extends PDOStatement
{
    public static string $failOn = '';

    public static bool $throw = false;

    /** @var list<string> */
    public static array $closes = [];

    protected function __construct() {}

    public static function reset(string $failOn, bool $throw): void
    {
        self::$failOn = $failOn;
        self::$throw = $throw;
        self::$closes = [];
    }

    public function closeCursor(): bool
    {
        self::$closes[] = $this->queryString;
        if (self::$failOn === '' || ! str_contains($this->queryString, self::$failOn)) {
            return parent::closeCursor();
        }
        if (self::$throw) {
            $failure = new PDOException('SQLSTATE[HY000]: General error: 2014 synthetic close failure');
            $failure->errorInfo = ['HY000', 2014, 'synthetic close failure'];

            throw $failure;
        }

        return false;
    }
}
