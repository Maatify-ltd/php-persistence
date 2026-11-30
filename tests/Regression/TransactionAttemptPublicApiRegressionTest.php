<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression;

use JsonSerializable;
use Maatify\PhpPersistence\Transaction\Command\TransactionDecisionCommand;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptCleanupStatusEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptConnectionObservationEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptFailureStageEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

/** Pins the WU-W transaction attempt contract approved in R4 of #121 and recorded in DEC-041. */
final class TransactionAttemptPublicApiRegressionTest extends TestCase
{
    public function testAttemptSignaturesAndNamedArguments(): void
    {
        $class = new ReflectionClass(PdoTransactionAttempt::class);
        self::assertSame('Maatify\PhpPersistence\Transaction\Repository', $class->getNamespaceName());
        self::assertTrue($class->isFinal());
        self::assertFalse($class->isReadOnly());
        self::assertSame([], $class->getConstructor()?->getParameters());

        foreach (['run', 'runWithDecision'] as $name) {
            $method = $class->getMethod($name);
            self::assertSame(
                ['pdo' => PDO::class, 'callback' => 'callable'],
                array_combine(
                    array_map(static fn(\ReflectionParameter $p): string => $p->getName(), $method->getParameters()),
                    array_map(static fn(\ReflectionParameter $p): string => (string) $p->getType(), $method->getParameters()),
                ),
                $name,
            );
            self::assertSame('mixed', (string) $method->getReturnType(), $name);
        }
        $settlement = $class->getMethod('settlement');
        self::assertSame([], $settlement->getParameters());
        $type = $settlement->getReturnType();
        self::assertInstanceOf(ReflectionNamedType::class, $type);
        self::assertTrue($type->allowsNull());
        self::assertSame(TransactionAttemptSettlementDTO::class, $type->getName());
        self::assertSame(
            ['__construct', 'run', 'runWithDecision', 'settlement', '__serialize', '__unserialize'],
            array_map(static fn(\ReflectionMethod $m): string => $m->getName(), $class->getMethods(\ReflectionMethod::IS_PUBLIC)),
        );
    }

    public function testDecisionCommandIsAnIndependentReadonlyType(): void
    {
        $class = new ReflectionClass(TransactionDecisionCommand::class);
        self::assertSame('Maatify\PhpPersistence\Transaction\Command', $class->getNamespaceName());
        self::assertTrue($class->isFinal());
        self::assertTrue($class->isReadOnly());
        self::assertTrue($class->getConstructor()?->isPrivate());
        self::assertSame(['isApply', 'payload'], array_map(static fn(\ReflectionProperty $p): string => $p->getName(), $class->getProperties()));
        foreach (['apply', 'discard'] as $factory) {
            $method = $class->getMethod($factory);
            self::assertTrue($method->isStatic());
            // PHP 8.4 reports the declared `self`; later versions may report the resolved class name.
            self::assertContains((string) $method->getReturnType(), ['self', TransactionDecisionCommand::class]);
            self::assertSame(['payload'], array_map(static fn(\ReflectionParameter $p): string => $p->getName(), $method->getParameters()));
            self::assertNull($method->getParameters()[0]->getDefaultValue());
        }
        self::assertFalse($class->getParentClass(), 'An independent type, not the Verified command.');
    }

    public function testSettlementIsADataOnlyReceiptWithFixedFieldOrder(): void
    {
        $class = new ReflectionClass(TransactionAttemptSettlementDTO::class);
        self::assertTrue($class->isFinal());
        self::assertTrue($class->isReadOnly());
        self::assertTrue($class->implementsInterface(JsonSerializable::class));
        self::assertSame([
            'ownership' => TransactionAttemptOwnershipEnum::class,
            'operationOutcome' => TransactionAttemptOperationOutcomeEnum::class,
            'transactionOutcome' => TransactionAttemptTransactionOutcomeEnum::class,
            'connectionObservation' => TransactionAttemptConnectionObservationEnum::class,
            'hostAction' => TransactionAttemptHostActionEnum::class,
            'failureStage' => '?' . TransactionAttemptFailureStageEnum::class,
            'cleanupStatus' => TransactionAttemptCleanupStatusEnum::class,
            'failureSqlState' => '?string',
            'failureDriverCode' => '?int',
            'cleanupFailureStage' => '?' . TransactionAttemptFailureStageEnum::class,
            'cleanupSqlState' => '?string',
            'cleanupDriverCode' => '?int',
        ], array_combine(
            array_map(static fn(\ReflectionParameter $p): string => $p->getName(), $class->getConstructor()?->getParameters() ?? []),
            array_map(static fn(\ReflectionParameter $p): string => (string) $p->getType(), $class->getConstructor()?->getParameters() ?? []),
        ));
    }

    public function testEnumCasesAndWireCodes(): void
    {
        $expected = [
            TransactionAttemptOwnershipEnum::class => ['NotAdmitted' => 'NOT_ADMITTED', 'Owned' => 'OWNED', 'HostSavepoint' => 'HOST_SAVEPOINT'],
            TransactionAttemptOperationOutcomeEnum::class => ['NotRun' => 'NOT_RUN', 'PendingHost' => 'PENDING_HOST', 'Committed' => 'COMMITTED', 'RolledBack' => 'ROLLED_BACK', 'LocalUndone' => 'LOCAL_UNDONE', 'Unknown' => 'UNKNOWN'],
            TransactionAttemptTransactionOutcomeEnum::class => ['NotStarted' => 'NOT_STARTED', 'NotOwnedPending' => 'NOT_OWNED_PENDING', 'Committed' => 'COMMITTED', 'RolledBack' => 'ROLLED_BACK', 'Lost' => 'LOST', 'Unknown' => 'UNKNOWN'],
            TransactionAttemptConnectionObservationEnum::class => ['NotObserved' => 'NOT_OBSERVED', 'IdleObserved' => 'IDLE_OBSERVED', 'ActiveObserved' => 'ACTIVE_OBSERVED', 'Unconfirmed' => 'UNCONFIRMED'],
            TransactionAttemptHostActionEnum::class => ['None' => 'NONE', 'ResolveHostScope' => 'RESOLVE_HOST_SCOPE', 'StopAndReconcileConnection' => 'STOP_AND_RECONCILE_CONNECTION'],
            TransactionAttemptCleanupStatusEnum::class => ['NotNeeded' => 'NOT_NEEDED', 'Confirmed' => 'CONFIRMED', 'Unconfirmed' => 'UNCONFIRMED'],
            TransactionAttemptFailureStageEnum::class => [
                'Admission' => 'ADMISSION',
                'Preflight' => 'PREFLIGHT',
                'Begin' => 'BEGIN',
                'ConfirmStart' => 'CONFIRM_START',
                'OpenSavepoint' => 'OPEN_SAVEPOINT',
                'Callback' => 'CALLBACK',
                'Decision' => 'DECISION',
                'ConfirmBeforeEnd' => 'CONFIRM_BEFORE_END',
                'WitnessRelease' => 'WITNESS_RELEASE',
                'Commit' => 'COMMIT',
                'Rollback' => 'ROLLBACK',
                'RollbackToSavepoint' => 'ROLLBACK_TO_SAVEPOINT',
                'ReleaseSavepoint' => 'RELEASE_SAVEPOINT',
                'ConfirmAfterEnd' => 'CONFIRM_AFTER_END',
                'Lifecycle' => 'LIFECYCLE',
            ],
        ];

        foreach ($expected as $enum => $cases) {
            self::assertSame('Maatify\PhpPersistence\Transaction\Enum', (new ReflectionClass($enum))->getNamespaceName());
            self::assertSame($cases, array_column($enum::cases(), 'value', 'name'), $enum);
        }
    }
}
