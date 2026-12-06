<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression;

use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoOneShotTransactionAttempt;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;

/** Pins the #136 U1 replacement surface: the same public API as the deprecated facade, under a distinct FQCN. */
final class OneShotTransactionAttemptPublicApiRegressionTest extends TestCase
{
    /** @return iterable<string, array{class-string<PdoOneShotTransactionAttempt>|class-string<PdoTransactionAttempt>}> */
    public static function facades(): iterable
    {
        yield 'one-shot' => [PdoOneShotTransactionAttempt::class];
        yield 'deprecated' => [PdoTransactionAttempt::class];
    }

    /** @param class-string<PdoOneShotTransactionAttempt>|class-string<PdoTransactionAttempt> $facade */
    #[DataProvider('facades')]
    public function testBothFacadesExposeTheSamePublicSurface(string $facade): void
    {
        $class = new ReflectionClass($facade);
        self::assertSame('Maatify\PhpPersistence\Transaction\Repository', $class->getNamespaceName());
        self::assertTrue($class->isFinal());
        self::assertFalse($class->isReadOnly());
        self::assertSame([], $class->getConstructor()?->getParameters());
        self::assertSame(
            ['__construct', 'run', 'runWithDecision', 'settlement', '__serialize', '__unserialize'],
            array_map(static fn(ReflectionMethod $m): string => $m->getName(), $class->getMethods(ReflectionMethod::IS_PUBLIC)),
        );
        foreach (['run', 'runWithDecision'] as $name) {
            $method = $class->getMethod($name);
            self::assertSame(
                ['pdo' => PDO::class, 'callback' => 'callable'],
                array_combine(
                    array_map(static fn(ReflectionParameter $p): string => $p->getName(), $method->getParameters()),
                    array_map(static fn(ReflectionParameter $p): string => (string) $p->getType(), $method->getParameters()),
                ),
                $name,
            );
            self::assertSame('mixed', (string) $method->getReturnType(), $name);
        }
        $settlement = $class->getMethod('settlement');
        self::assertSame([], $settlement->getParameters());
        self::assertSame('?' . TransactionAttemptSettlementDTO::class, (string) $settlement->getReturnType());
        self::assertTrue($class->getMethod('__clone')->isPrivate());
        self::assertFalse($class->getParentClass());
        self::assertSame([], $class->getInterfaceNames());
    }

    public function testOnlyTheLegacyFacadeIsDeprecatedAndNamesItsReplacement(): void
    {
        $legacy = (string) (new ReflectionClass(PdoTransactionAttempt::class))->getDocComment();
        $replacement = (string) (new ReflectionClass(PdoOneShotTransactionAttempt::class))->getDocComment();

        self::assertStringContainsString('@deprecated Use {@see PdoOneShotTransactionAttempt}', $legacy);
        self::assertStringNotContainsString('@deprecated', $replacement);
        self::assertSame(
            'Maatify\PhpPersistence\Transaction\Exception',
            (new ReflectionClass(TransactionLifecycleException::class))->getNamespaceName(),
        );
    }
}
