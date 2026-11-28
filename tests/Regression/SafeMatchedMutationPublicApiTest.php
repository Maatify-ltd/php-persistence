<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression;

use JsonSerializable;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO as Settlement;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException as Failure;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SensitiveParameter;

/** Locks the additive R3 API and data-only settlement at the consumer-facing boundary. */
final class SafeMatchedMutationPublicApiTest extends TestCase
{
    public function testPlanAndAttemptSignaturesPreserveNamedArguments(): void
    {
        $plan = new ReflectionClass(Plan::class);
        self::assertTrue($plan->isFinal() && $plan->isReadOnly());

        $constructor = $plan->getConstructor();
        self::assertNotNull($constructor);
        self::assertTrue($constructor->isPublic());
        self::assertParameters($constructor, [
            'schema' => 'string',
            'table' => 'string',
            'keyColumn' => 'string',
            'writableColumns' => 'array',
        ]);

        $attempt = new ReflectionClass(Attempt::class);
        self::assertTrue($attempt->isFinal());

        $run = $attempt->getMethod('run');
        self::assertTrue($run->isPublic() && !$run->isStatic());
        self::assertSame('bool', (string) $run->getReturnType());
        self::assertParameters($run, [
            'pdo' => PDO::class,
            'plan' => Plan::class,
            'key' => 'int',
            'assignments' => 'array',
            'ownership' => Ownership::class,
        ]);
        self::assertCount(1, $run->getParameters()[0]->getAttributes(SensitiveParameter::class));
        self::assertCount(1, $run->getParameters()[3]->getAttributes(SensitiveParameter::class));

        $settlement = $attempt->getMethod('settlement');
        self::assertTrue($settlement->isPublic() && !$settlement->isStatic());
        self::assertSame('?' . Settlement::class, (string) $settlement->getReturnType());
        self::assertParameters($settlement, []);

        self::assertNull((new Attempt())->settlement());
        self::assertSame(['Owned', 'JoinHost'], array_column(Ownership::cases(), 'name'));
    }

    public function testSettlementAndFailureExposeOnlyTypedDiagnosticData(): void
    {
        $settlement = new ReflectionClass(Settlement::class);
        self::assertTrue($settlement->isFinal() && $settlement->isReadOnly());
        self::assertTrue($settlement->implementsInterface(JsonSerializable::class));

        $data = [
            'operationOutcome' => Effect::class,
            'transactionOutcome' => Transaction::class,
            'disposition' => Disposition::class,
            'failureStage' => '?' . Stage::class,
            'sqlState' => '?string',
            'driverCode' => '?int',
        ];
        foreach ($data as $name => $type) {
            $property = $settlement->getProperty($name);
            self::assertTrue($property->isPublic() && $property->isReadOnly(), $name);
            self::assertSame($type, (string) $property->getType(), $name);
        }

        $failure = new ReflectionClass(Failure::class);
        self::assertTrue($failure->isFinal());
        self::assertTrue($failure->isSubclassOf(SystemMaatifyException::class));
        self::assertTrue($failure->implementsInterface(PhpPersistenceExceptionInterface::class));
        foreach (['sqlState' => '?string', 'driverCode' => '?int'] as $name => $type) {
            $property = $failure->getProperty($name);
            self::assertTrue($property->isPublic() && $property->isReadOnly(), $name);
            self::assertSame($type, (string) $property->getType(), $name);
        }
        $stage = $failure->getProperty('failureStage');
        self::assertTrue($stage->isPublic() && $stage->isReadOnly());
        self::assertSame(Stage::class, (string) $stage->getType());
    }

    public function testExecutionFailureConstructorPreservesNamedArgumentsAndDefaults(): void
    {
        $constructor = (new ReflectionClass(Failure::class))->getConstructor();
        self::assertNotNull($constructor);
        self::assertTrue($constructor->isPublic());
        $signature = [
            'message' => 'string',
            'failureStage' => Stage::class,
            'sqlState' => '?string',
            'driverCode' => '?int',
        ];
        self::assertParameters($constructor, $signature, ['sqlState' => null, 'driverCode' => null]);

        $failure = new Failure(message: 'The update was not acknowledged.', failureStage: Stage::Update);
        self::assertSame('The update was not acknowledged.', $failure->getMessage());
        self::assertSame(Stage::Update, $failure->failureStage);
        self::assertNull($failure->sqlState);
        self::assertNull($failure->driverCode);
    }

    public function testStableJsonSeparatesOperationTransactionAndDisposition(): void
    {
        $failure = new Settlement(Effect::LocalUndone, Transaction::Unknown, Disposition::DiscardRequired, Stage::Update, '23000', 1062);
        self::assertSame(
            '{"operationOutcome":"LOCAL_UNDONE","transactionOutcome":"UNKNOWN","disposition":"DISCARD_REQUIRED","failureStage":"UPDATE","sqlState":"23000","driverCode":1062}',
            json_encode($failure, JSON_THROW_ON_ERROR),
        );
        self::assertSame(
            '{"operationOutcome":"PENDING_HOST","transactionOutcome":"HOST_ACTIVE","disposition":"HOST_ACTIVE_CONFIRMED","failureStage":null,"sqlState":null,"driverCode":null}',
            json_encode(new Settlement(Effect::PendingHost, Transaction::HostActive, Disposition::HostActiveConfirmed, null, null, null), JSON_THROW_ON_ERROR),
        );

        self::assertEqualsCanonicalizing(
            ['NOT_RUN', 'NO_MATCH', 'PENDING_HOST', 'COMMITTED', 'NO_WRITE', 'ROLLED_BACK', 'LOCAL_UNDONE', 'UNKNOWN'],
            array_map(static fn(Effect $effect): string => (new Settlement($effect, Transaction::Unknown, Disposition::DiscardRequired, null, null, null))->jsonSerialize()['operationOutcome'], Effect::cases()),
        );
        self::assertEqualsCanonicalizing(
            ['NOT_OBSERVED', 'UNKNOWN', 'ROLLED_BACK', 'HOST_ACTIVE', 'COMMITTED', 'HOST_LOST'],
            array_map(static fn(Transaction $transaction): string => (new Settlement(Effect::NotRun, $transaction, Disposition::DiscardRequired, null, null, null))->jsonSerialize()['transactionOutcome'], Transaction::cases()),
        );
        self::assertEqualsCanonicalizing(
            ['NO_ACCESS', 'DISCARD_REQUIRED', 'IDLE_CONFIRMED', 'HOST_ACTIVE_CONFIRMED'],
            array_map(static fn(Disposition $disposition): string => (new Settlement(Effect::NotRun, Transaction::Unknown, $disposition, null, null, null))->jsonSerialize()['disposition'], Disposition::cases()),
        );
        self::assertEqualsCanonicalizing(
            ['ADMISSION', 'PROBE', 'BEGIN', 'SAVEPOINT', 'READ', 'UPDATE', 'RELEASE', 'ROLLBACK_TO', 'ROLLBACK', 'COMMIT', 'CONFIRMATION'],
            array_map(static fn(Stage $stage): ?string => (new Settlement(Effect::NotRun, Transaction::Unknown, Disposition::DiscardRequired, $stage, null, null))->jsonSerialize()['failureStage'], Stage::cases()),
        );
    }

    /**
     * @param array<string, string> $expected
     * @param array<string, null> $defaults
     */
    private static function assertParameters(ReflectionMethod $method, array $expected, array $defaults = []): void
    {
        $actual = [];
        $actualDefaults = [];
        foreach ($method->getParameters() as $parameter) {
            $name = $parameter->getName();
            $actual[$name] = (string) $parameter->getType();
            if ($parameter->isDefaultValueAvailable()) {
                $actualDefaults[$name] = $parameter->getDefaultValue();
            }
        }
        self::assertSame($expected, $actual);
        self::assertSame($defaults, $actualDefaults);
    }
}
