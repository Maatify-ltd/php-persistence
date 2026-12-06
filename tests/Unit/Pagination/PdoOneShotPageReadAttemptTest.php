<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Pagination;

use Error;
use LogicException;
use Maatify\Exceptions\Contracts\ApiAwareExceptionInterface;
use Maatify\Exceptions\Enum\ErrorCategoryEnum;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\DTO\PageReadSettlementDTO;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\PhpPersistence\Pagination\Enum\PageReadFailureStageEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadPolicyEnum;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\Exception\InvalidPaginationQueryException;
use Maatify\PhpPersistence\Pagination\Exception\PaginationLifecycleException;
use Maatify\PhpPersistence\Pagination\Repository\PdoOneShotPageReadAttempt;
use Maatify\PhpPersistence\Pagination\Repository\PdoPageReadAttempt;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

/**
 * Structural assertions (shape, hierarchy, serialization and constructor
 * behavior) and runtime scenarios that need no database. The Owned and
 * Host-managed read behavior of both facades is exercised against a real
 * server in the integration suite.
 */
final class PdoOneShotPageReadAttemptTest extends TestCase
{
    /** @return iterable<string, array{class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt>, class-string<Throwable>}> */
    public static function facades(): iterable
    {
        yield 'new' => [PdoOneShotPageReadAttempt::class, PaginationLifecycleException::class];
        yield 'legacy' => [PdoPageReadAttempt::class, LogicException::class];
    }

    /** @return iterable<string, array{class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt>}> */
    public static function facadeClasses(): iterable
    {
        yield 'new' => [PdoOneShotPageReadAttempt::class];
        yield 'legacy' => [PdoPageReadAttempt::class];
    }

    public function testPublicShapeAndDefaultsMatchThePublishedContract(): void
    {
        $new = new ReflectionClass(PdoOneShotPageReadAttempt::class);
        $old = new ReflectionClass(PdoPageReadAttempt::class);

        self::assertTrue($new->isFinal());
        self::assertSame([], $new->getInterfaceNames());
        self::assertFalse($new->getParentClass());
        foreach (['__construct', 'run', 'settlement'] as $name) {
            self::assertSame($this->signature($old->getMethod($name)), $this->signature($new->getMethod($name)), $name);
        }
        $public = static fn(ReflectionClass $class): array => array_map(
            static fn(ReflectionMethod $method): string => $method->getName(),
            array_values(array_filter($class->getMethods(), static fn(ReflectionMethod $method): bool => $method->isPublic())),
        );
        self::assertSame($public($old), $public($new), 'No other public capability, mode or extension point.');
        self::assertSame(['__construct', 'run', 'settlement', '__serialize', '__unserialize'], $public($new));
        self::assertTrue($new->getMethod('__clone')->isPrivate());
        self::assertFalse($new->getProperty('policy')->isPublic());
        self::assertTrue($new->getProperty('policy')->isReadOnly());
        self::assertSame(PageReadPolicyEnum::SnapshotRequired, $new->getConstructor()?->getParameters()[0]->getDefaultValue());
    }

    public function testLifecycleExceptionHierarchyAndMarker(): void
    {
        $refusal = new PaginationLifecycleException('x');

        self::assertInstanceOf(SystemMaatifyException::class, $refusal);
        self::assertInstanceOf(PhpPersistenceExceptionInterface::class, $refusal);
        self::assertInstanceOf(ApiAwareExceptionInterface::class, $refusal);
        self::assertNotContains(LogicException::class, class_parents(PaginationLifecycleException::class));
        self::assertSame(ErrorCodeEnum::MAATIFY_ERROR, $refusal->getErrorCode());
        self::assertSame(ErrorCategoryEnum::SYSTEM, $refusal->getCategory());
        self::assertSame(500, $refusal->getHttpStatus());
        self::assertFalse($refusal->isSafe());
        self::assertTrue((new ReflectionClass(PaginationLifecycleException::class))->isFinal());
    }

    /**
     * @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class
     * @param class-string<Throwable> $refusal
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('facades')]
    public function testRepeatIsRefusedBeforeDriverIoAndKeepsTheOriginalReceipt(string $class, string $refusal): void
    {
        // An uninitialized subclass fails on any driver call: the repeat refusal must come first.
        $subclass = new class extends PDO {
            public function __construct() {}
        };
        $attempt = new $class();
        $first = $this->thrownBy(fn() => $this->runPage($attempt, $subclass));
        self::assertInstanceOf(InvalidPaginationQueryException::class, $first);
        $receipt = $attempt->settlement();
        self::assertInstanceOf(PageReadSettlementDTO::class, $receipt);
        self::assertSame(PageReadFailureStageEnum::Admission, $receipt->failureStage);

        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $second = $this->thrownBy(fn() => $this->runPage($attempt, $subclass));
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }

        self::assertSame($refusal, $second::class);
        self::assertSame($receipt, $attempt->settlement());
        foreach ($second->getTrace() as $frame) {
            if (($frame['class'] ?? '') === $class) {
                self::assertNotContains($subclass, $frame['args'] ?? [], 'A repeated call drops the driver before its refusal.');
            }
        }
    }

    /**
     * @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class
     * @param class-string<Throwable> $refusal
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('facades')]
    public function testSerializationAndRestorationAreRefusedUnconditionally(string $class, string $refusal): void
    {
        $attempt = new $class();
        self::assertSame($refusal, $this->thrownBy(static fn() => serialize($attempt))::class);
        self::assertSame($refusal, $this->thrownBy(static fn() => $attempt->__serialize())::class);

        $name = strlen($class) . ':"' . $class . '"';
        $payloads = [
            'empty' => 'O:' . $name . ':0:{}',
            'crafted policy' => 'O:' . $name . ':1:{s:' . (strlen($class) + 8) . ':"' . "\0" . $class . "\0" . 'policy";i:1;}',
            'crafted started state' => 'O:' . $name . ':2:{s:' . (strlen($class) + 9) . ':"' . "\0" . $class . "\0" . 'started";b:0;s:1:"x";N;}',
            'malformed' => 'O:' . $name . ':1:{i:0;i:0;}',
        ];
        foreach ($payloads as $label => $payload) {
            $failure = $this->thrownBy(static fn() => unserialize($payload));
            self::assertSame($refusal, $failure::class, $label);
        }

        $bare = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        self::assertNull($bare->settlement(), 'Observing a constructor-less instance stays compatible.');
        self::assertSame($refusal, $this->thrownBy(static fn() => unserialize('O:' . $name . ':0:{}'))::class);
        self::assertSame($refusal, $this->thrownBy(static fn() => $bare->__unserialize([]))::class);
        self::assertNull($bare->settlement());
    }

    /** @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class */
    #[\PHPUnit\Framework\Attributes\DataProvider('facadeClasses')]
    public function testCloneIsAnEngineErrorNotALibraryRefusal(string $class): void
    {
        $attempt = new $class();
        $failure = $this->thrownBy(static fn() => clone($attempt));

        self::assertInstanceOf(Error::class, $failure);
        self::assertNotInstanceOf(PhpPersistenceExceptionInterface::class, $failure);
    }

    /** @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class */
    #[\PHPUnit\Framework\Attributes\DataProvider('facadeClasses')]
    public function testRepeatedConstructorCallIsAnEngineErrorAndNeverResetsTheAttempt(string $class): void
    {
        $subclass = new class extends PDO {
            public function __construct() {}
        };
        $attempt = new $class(PageReadPolicyEnum::SnapshotOrHostTransaction);
        $this->thrownBy(fn() => $this->runPage($attempt, $subclass));
        $receipt = $attempt->settlement();

        $failure = $this->thrownBy(static fn() => $attempt->__construct(PageReadPolicyEnum::SnapshotRequired));

        self::assertInstanceOf(Error::class, $failure);
        self::assertNotInstanceOf(PhpPersistenceExceptionInterface::class, $failure);
        self::assertSame($receipt, $attempt->settlement(), 'The terminal receipt is not reset.');
        $second = $this->thrownBy(fn() => $this->runPage($attempt, $subclass));
        self::assertNotInstanceOf(InvalidPaginationQueryException::class, $second, 'The attempt stays consumed.');
        $policy = (new ReflectionClass($class))->getProperty('policy');
        self::assertSame(PageReadPolicyEnum::SnapshotOrHostTransaction, $policy->getValue($attempt), 'The policy is immutable.');
    }

    /** @param class-string<PdoOneShotPageReadAttempt|PdoPageReadAttempt> $class */
    #[\PHPUnit\Framework\Attributes\DataProvider('facadeClasses')]
    public function testConstructorLessInstanceDoesNotInventADefaultPolicy(string $class): void
    {
        $bare = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $subclass = new class extends PDO {
            public function __construct() {}
        };

        // Admission is refused before the policy is ever needed, as published.
        self::assertInstanceOf(InvalidPaginationQueryException::class, $this->thrownBy(fn() => $this->runPage($bare, $subclass)));
        self::assertFalse((new ReflectionClass($class))->getProperty('policy')->isInitialized($bare), 'No default policy is invented.');
    }

    private function signature(ReflectionMethod $method): string
    {
        $parts = [];
        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            $parts[] = ($type instanceof ReflectionNamedType ? $type->getName() : (string) $type) . ' $' . $parameter->getName()
                . ($parameter->isDefaultValueAvailable() ? ' = ' . var_export($parameter->getDefaultValue(), true) : '');
        }

        return $method->getName() . '(' . implode(', ', $parts) . '): ' . $method->getReturnType();
    }

    /** @return PageResultDTO<array<string, mixed>> */
    private function runPage(PdoOneShotPageReadAttempt|PdoPageReadAttempt $attempt, PDO $pdo): PageResultDTO
    {
        return $attempt->run(
            $pdo,
            new PdoPaginationQueryDescriptor('SELECT COUNT(*) FROM t', [], 'SELECT COUNT(*) FROM t', [], 'SELECT id FROM t', []),
            new PageRequest(),
            new PaginationConfig(new SortWhitelist(['id' => 'id']), 'id', SortDirectionEnum::Asc, 'id', SortDirectionEnum::Asc),
            static fn(array $row): array => $row,
        );
    }

    private function thrownBy(callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $failure) {
            return $failure;
        }

        self::fail('Expected a Throwable.');
    }
}
