<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use PDO;
use PDOStatement;
use SensitiveParameterValue;
use Throwable;

/**
 * The library-frame boundary of DEC-041 §5 / DEC-048 §3/6, as the existing trace tests apply it: a library frame,
 * along the whole previous chain, whose ordinary arguments carry a driver object directly, inside ordinary arrays,
 * or inside a SensitiveParameterValue. Arbitrary object graphs are out of scope.
 */
final class TraceBoundary
{
    /** @return list<string> */
    public static function driverFrames(Throwable $failure): array
    {
        $found = [];
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            foreach ($current->getTrace() as $frame) {
                $class = $frame['class'] ?? null;
                if (! is_string($class) || ! str_starts_with($class, 'Maatify\\PhpPersistence\\') || str_starts_with($class, 'Maatify\\PhpPersistence\\Tests\\')) {
                    continue;
                }
                if (self::carriesDriver($frame['args'] ?? [])) {
                    $found[] = $class . '::' . $frame['function'];
                }
            }
        }

        return $found;
    }

    public static function carriesDriver(mixed $value, int $depth = 0): bool
    {
        if ($value instanceof SensitiveParameterValue) {
            return self::carriesDriver($value->getValue(), $depth + 1);
        }
        if ($value instanceof PDO || $value instanceof PDOStatement) {
            return true;
        }
        if (is_array($value) && $depth < 16) {
            foreach ($value as $item) {
                if (self::carriesDriver($item, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }
}
