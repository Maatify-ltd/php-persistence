<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction;

use Error;
use LogicException;
use Maatify\Exceptions\Contracts\ApiAwareExceptionInterface;
use Maatify\Exceptions\Enum\ErrorCategoryEnum;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\MaatifyException;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Transaction\Command\TransactionDecisionCommand;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoOneShotTransactionAttempt;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt;
use Maatify\PhpPersistence\Transaction\Repository\TransactionAttemptExecution;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Pins the #136 U1 contract: every lifecycle refusal that the one-shot attempt
 * itself creates (repeat, serialization, restoration) is a Maatify exception,
 * the deprecated facade keeps its LogicException contract, and both are thin
 * facades over one internal engine. The private clone rejection is an
 * engine-generated Error, not a library-created refusal. Reentry from a running
 * callback needs a real connection and is covered by the integration suite.
 */
final class PdoOneShotTransactionAttemptTest extends TestCase
{
    private const CRAFTED_PAYLOADS = [
        'empty' => '0:{}',
        'arbitrary fields' => '3:{s:7:"started";b:0;s:9:"execution";N;s:5:"extra";i:1;}',
        'forged execution object' => '1:{s:9:"execution";O:%d:"%s":0:{}}',
    ];

    /** @return iterable<string, array{class-string<PdoOneShotTransactionAttempt>|class-string<PdoTransactionAttempt>}> */
    public static function facades(): iterable
    {
        yield 'one-shot' => [PdoOneShotTransactionAttempt::class];
        yield 'deprecated' => [PdoTransactionAttempt::class];
    }

    /**
     * @param class-string<PdoOneShotTransactionAttempt>|class-string<PdoTransactionAttempt> $facade
     * @return class-string<Throwable>
     */
    private static function lifecycleType(string $facade): string
    {
        return $facade === PdoOneShotTransactionAttempt::class ? TransactionLifecycleException::class : LogicException::class;
    }

    public function testLifecycleExceptionIsAMaatifySystemExceptionWithThePackageMarker(): void
    {
        $exception = new TransactionLifecycleException('misuse');

        self::assertInstanceOf(MaatifyException::class, $exception);
        self::assertInstanceOf(ApiAwareExceptionInterface::class, $exception);
        self::assertInstanceOf(PhpPersistenceExceptionInterface::class, $exception);
        self::assertInstanceOf(RuntimeException::class, $exception);
        self::assertFalse(self::derives($exception::class, LogicException::class));
        self::assertSame(ErrorCodeEnum::MAATIFY_ERROR, $exception->getErrorCode());
        self::assertSame(ErrorCategoryEnum::SYSTEM, $exception->getCategory());
        self::assertSame(500, $exception->getHttpStatus());
        self::assertFalse($exception->isSafe());
        self::assertTrue((new ReflectionClass(TransactionLifecycleException::class))->isFinal());
    }

    /** @param class-string<PdoOneShotTransactionAttempt>|class-string<PdoTransactionAttempt> $facade */
    #[DataProvider('facades')]
    public function testRepeatedCallsOfBothEntriesAreRefusedBeforeAnyDriverCallAndNeverReplaceTheReceipt(string $facade): void
    {
        // An uninitialized subclass would fail on any driver call: refusal must come first.
        $subclass = new class extends PDO {
            public function __construct() {}
        };
        $expected = self::lifecycleType($facade);

        foreach (['run', 'runWithDecision'] as $mode) {
            $attempt = new $facade();
            self::assertNull(self::receiptOf($attempt));
            $callback = static fn(): TransactionDecisionCommand => TransactionDecisionCommand::apply();

            $first = $this->thrownBy(static fn() => $attempt->{$mode}($subclass, $callback));
            self::assertInstanceOf(InvalidTransactionConfigurationException::class, $first, $mode);
            $receipt = self::receiptOf($attempt);
            self::assertNotNull($receipt);

            $previous = ini_get('zend.exception_ignore_args');
            ini_set('zend.exception_ignore_args', '0');
            try {
                $second = $this->thrownBy(static fn() => $attempt->run($subclass, $callback));
                $third = $this->thrownBy(static fn() => $attempt->runWithDecision($subclass, $callback));
            } finally {
                ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
            }

            foreach ([$second, $third] as $refusal) {
                self::assertInstanceOf($expected, $refusal, $mode);
                self::assertSame('A transaction attempt can only run once.', $refusal->getMessage());
                foreach ($refusal->getTrace() as $frame) {
                    if (($frame['class'] ?? '') === $facade) {
                        self::assertNotContains($subclass, $frame['args'] ?? [], 'A refused call drops the driver first.');
                    }
                }
            }
            self::assertSame($receipt, self::receiptOf($attempt), 'A refused call never overwrites the receipt.');
        }
    }

    /** @param class-string<PdoOneShotTransactionAttempt>|class-string<PdoTransactionAttempt> $facade */
    #[DataProvider('facades')]
    public function testSerializationAndRestorationAreRefusedWithTheFacadeType(string $facade): void
    {
        $expected = self::lifecycleType($facade);
        $attempt = new $facade();

        self::assertInstanceOf($expected, $this->thrownBy(static fn() => serialize($attempt)));
        self::assertInstanceOf($expected, $this->thrownBy(static fn() => $attempt->__serialize()));
        self::assertInstanceOf(Error::class, $this->thrownBy(static fn() => clone($attempt)));
        self::assertNull(self::receiptOf($attempt));

        $name = $facade;
        foreach (self::CRAFTED_PAYLOADS as $label => $fields) {
            $fields = str_contains($fields, '%d')
                ? sprintf($fields, strlen(TransactionAttemptExecution::class), TransactionAttemptExecution::class)
                : $fields;
            $payload = 'O:' . strlen($name) . ':"' . $name . '":' . $fields;
            $failure = $this->thrownBy(static fn() => unserialize($payload));
            self::assertInstanceOf($expected, $failure, $label);
        }
    }

    /** @param class-string<PdoOneShotTransactionAttempt>|class-string<PdoTransactionAttempt> $facade */
    #[DataProvider('facades')]
    public function testRestorationRefusalNeedsNoConstructorAndReadsNoState(string $facade): void
    {
        $expected = self::lifecycleType($facade);
        $allocated = (new ReflectionClass($facade))->newInstanceWithoutConstructor();

        self::assertInstanceOf($expected, $this->thrownBy(static fn() => $allocated->__unserialize([])));
        self::assertInstanceOf($expected, $this->thrownBy(static fn() => $allocated->__unserialize(['execution' => 'forged', 'started' => true])));
        self::assertInstanceOf($expected, $this->thrownBy(static fn() => $allocated->__serialize()));
        // Without a constructor the attempt is still a usable, unconsumed one-shot object.
        self::assertNull(self::receiptOf($allocated));
    }

    /** @param class-string<PdoOneShotTransactionAttempt>|class-string<PdoTransactionAttempt> $facade */
    #[DataProvider('facades')]
    public function testARepeatedExplicitConstructorCallNeverRevivesAConsumedAttempt(string $facade): void
    {
        $subclass = new class extends PDO {
            public function __construct() {}
        };
        $expected = self::lifecycleType($facade);
        $attempt = new $facade();
        $this->thrownBy(static fn() => $attempt->run($subclass, static fn(): int => 1));
        $receipt = self::receiptOf($attempt);
        self::assertNotNull($receipt);

        $attempt->__construct();

        self::assertSame($receipt, self::receiptOf($attempt));
        self::assertInstanceOf($expected, $this->thrownBy(static fn() => $attempt->run($subclass, static fn(): int => 1)));
        self::assertSame($receipt, self::receiptOf($attempt));
    }

    /** @param class-string<PdoOneShotTransactionAttempt>|class-string<PdoTransactionAttempt> $facade */
    #[DataProvider('facades')]
    public function testAnUnconsumedAttemptStaysUsableAfterARepeatedConstructorCall(string $facade): void
    {
        $subclass = new class extends PDO {
            public function __construct() {}
        };
        $attempt = new $facade();
        $attempt->__construct();

        $failure = $this->thrownBy(static fn() => $attempt->run($subclass, static fn(): int => 1));

        self::assertInstanceOf(InvalidTransactionConfigurationException::class, $failure, 'The first call is still admitted for evaluation.');
    }

    public function testLegacyLifecycleTypeIsNotMaatifyAndTheReplacementIsNotALogicException(): void
    {
        $legacy = $this->thrownBy(static fn() => serialize(new PdoTransactionAttempt()));
        $replacement = $this->thrownBy(static fn() => serialize(new PdoOneShotTransactionAttempt()));

        self::assertTrue(self::derives($legacy::class, LogicException::class));
        self::assertFalse(self::derives($legacy::class, PhpPersistenceExceptionInterface::class));
        self::assertFalse(self::derives($legacy::class, MaatifyException::class));
        self::assertTrue(self::derives($replacement::class, TransactionLifecycleException::class));
        self::assertFalse(self::derives($replacement::class, LogicException::class));
    }

    public function testBothFacadesAreThinOverOneInternalEngine(): void
    {
        foreach ([PdoOneShotTransactionAttempt::class, PdoTransactionAttempt::class] as $facade) {
            $reflection = new ReflectionClass($facade);
            self::assertTrue($reflection->isFinal(), $facade);
            $properties = array_values(array_filter($reflection->getProperties(), static fn(\ReflectionProperty $p): bool => ! $p->isStatic()));
            self::assertCount(1, $properties, $facade . ' holds one engine holder and no copied state.');
            self::assertSame('?' . TransactionAttemptExecution::class, (string) $properties[0]->getType(), $facade);
            $source = (string) file_get_contents((string) $reflection->getFileName());
            foreach (['SavepointScope', 'TransactionAttemptEvidence', 'COMMIT AND NO CHAIN', 'CONNECTION_ID', 'SAVEPOINT'] as $engineOnly) {
                self::assertStringNotContainsString($engineOnly, $source, $facade . ' must not copy engine logic: ' . $engineOnly);
            }
        }
    }

    /**
     * The source of the new facade and the shared engine instantiates no native
     * exception from a finite list of names and imports none of them. This checks
     * those two files only; it is not a guarantee about every Throwable that can
     * occur at runtime, such as an engine Error or an external Throwable.
     */
    public function testNewFacadeAndSharedEngineCreateNoNativeException(): void
    {
        foreach ([PdoOneShotTransactionAttempt::class, TransactionAttemptExecution::class] as $class) {
            $source = (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());
            $tokens = token_get_all($source);
            $names = [];
            $count = count($tokens);
            for ($i = 0; $i < $count; ++$i) {
                if (is_array($tokens[$i]) && $tokens[$i][0] === T_NEW) {
                    for ($j = $i + 1; $j < $count; ++$j) {
                        if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                            $names[] = $tokens[$j][1];

                            break;
                        }
                        if (! is_array($tokens[$j]) || $tokens[$j][0] !== T_WHITESPACE) {
                            break;
                        }
                    }
                }
            }
            foreach ($names as $name) {
                self::assertFalse(
                    in_array(ltrim($name, '\\'), ['LogicException', 'RuntimeException', 'InvalidArgumentException', 'DomainException', 'Exception', 'Error', 'TypeError', 'ValueError', 'UnexpectedValueException', 'OutOfBoundsException', 'BadMethodCallException'], true),
                    $class . ' creates the native exception ' . $name,
                );
            }
            self::assertDoesNotMatchRegularExpression('/^use\s+\\\\?(LogicException|RuntimeException|InvalidArgumentException|Exception|Error);/m', $source, $class);
        }
    }

    private static function derives(string $class, string $parent): bool
    {
        return is_a($class, $parent, true);
    }

    private static function receiptOf(PdoOneShotTransactionAttempt|PdoTransactionAttempt $attempt): ?TransactionAttemptSettlementDTO
    {
        return $attempt->settlement();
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
