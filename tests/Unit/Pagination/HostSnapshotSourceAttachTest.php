<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Pagination;

use Maatify\PhpPersistence\Pagination\Criteria\HostSnapshotCatalog;
use Maatify\PhpPersistence\Pagination\Exception\HostSnapshotPaginationException;
use Maatify\PhpPersistence\Pagination\Repository\PdoHostSnapshotSource;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use SensitiveParameterValue;

final class HostSnapshotSourceAttachTest extends TestCase
{
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testIneligibleAttachRejectionCarriesNoPdoInExceptionArguments(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $previous = ini_get('zend.exception_ignore_args');
        self::assertIsString($previous);
        ini_set('zend.exception_ignore_args', '0');

        try {
            PdoHostSnapshotSource::attachExclusive($pdo, new HostSnapshotCatalog([]));
            self::fail('Expected an ineligible PDO to be rejected.');
        } catch (HostSnapshotPaginationException $failure) {
            $attachFrameSeen = false;
            foreach ($failure->getTrace() as $frame) {
                $attachFrameSeen = $attachFrameSeen
                    || (($frame['class'] ?? null) === PdoHostSnapshotSource::class && $frame['function'] === 'attachExclusive');
                foreach ($frame['args'] ?? [] as $arg) {
                    self::assertNotInstanceOf(PDO::class, $arg);
                    self::assertNotInstanceOf(PDOStatement::class, $arg);
                    self::assertNotInstanceOf(SensitiveParameterValue::class, $arg);
                }
            }
            self::assertTrue($attachFrameSeen, 'The attach frame was not captured.');
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }
}
