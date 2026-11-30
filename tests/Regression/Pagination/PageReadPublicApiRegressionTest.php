<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression\Pagination;

use JsonSerializable;
use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\DTO\PageReadSettlementDTO;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\PhpPersistence\Pagination\Enum\PageReadCleanupStatusEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConnectionObservationEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConsistencyEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadFailureStageEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadHostActionEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadPolicyEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadScopeEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadTransactionOutcomeEnum;
use Maatify\PhpPersistence\Pagination\Repository\PdoPageReadAttempt;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

/** Pins the WU-R page read contract approved in R4 of #121 and recorded in DEC-040. */
final class PageReadPublicApiRegressionTest extends TestCase
{
    public function testAttemptSignatureNamedArgumentsAndDefaultPolicy(): void
    {
        $class = new ReflectionClass(PdoPageReadAttempt::class);
        self::assertSame('Maatify\PhpPersistence\Pagination\Repository', $class->getNamespaceName());
        self::assertTrue($class->isFinal());
        self::assertFalse($class->isReadOnly());

        $constructor = $class->getConstructor();
        self::assertNotNull($constructor);
        self::assertSame(['policy'], array_map(static fn(\ReflectionParameter $p): string => $p->getName(), $constructor->getParameters()));
        self::assertSame(PageReadPolicyEnum::SnapshotRequired, $constructor->getParameters()[0]->getDefaultValue());

        $run = $class->getMethod('run');
        self::assertSame(
            ['pdo' => PDO::class, 'query' => PdoPaginationQueryDescriptor::class, 'request' => PageRequest::class, 'config' => PaginationConfig::class, 'mapper' => 'callable'],
            array_combine(
                array_map(static fn(\ReflectionParameter $p): string => $p->getName(), $run->getParameters()),
                array_map(static fn(\ReflectionParameter $p): string => (string) $p->getType(), $run->getParameters()),
            ),
        );
        self::assertSame(PageResultDTO::class, (string) $run->getReturnType());
        $settlement = $class->getMethod('settlement');
        self::assertSame([], $settlement->getParameters());
        $type = $settlement->getReturnType();
        self::assertInstanceOf(ReflectionNamedType::class, $type);
        self::assertTrue($type->allowsNull());
        self::assertSame(PageReadSettlementDTO::class, $type->getName());
        self::assertSame(
            ['__construct', 'run', 'settlement', '__serialize', '__unserialize'],
            array_map(static fn(\ReflectionMethod $m): string => $m->getName(), $class->getMethods(\ReflectionMethod::IS_PUBLIC)),
        );
    }

    public function testSettlementIsADataOnlyReceiptWithFixedFieldOrder(): void
    {
        $class = new ReflectionClass(PageReadSettlementDTO::class);
        self::assertTrue($class->isFinal());
        self::assertTrue($class->isReadOnly());
        self::assertTrue($class->implementsInterface(JsonSerializable::class));
        self::assertSame([
            'scope' => PageReadScopeEnum::class,
            'consistency' => PageReadConsistencyEnum::class,
            'transactionOutcome' => PageReadTransactionOutcomeEnum::class,
            'connectionObservation' => PageReadConnectionObservationEnum::class,
            'hostAction' => PageReadHostActionEnum::class,
            'failureStage' => '?' . PageReadFailureStageEnum::class,
            'cleanupStatus' => PageReadCleanupStatusEnum::class,
            'failureSqlState' => '?string',
            'failureDriverCode' => '?int',
            'cleanupFailureStage' => '?' . PageReadFailureStageEnum::class,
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
            PageReadPolicyEnum::class => ['SnapshotRequired' => 'SNAPSHOT_REQUIRED', 'SnapshotOrHostTransaction' => 'SNAPSHOT_OR_HOST_TRANSACTION'],
            PageReadScopeEnum::class => ['NotAdmitted' => 'NOT_ADMITTED', 'Owned' => 'OWNED', 'HostManaged' => 'HOST_MANAGED'],
            PageReadConsistencyEnum::class => ['NotEstablished' => 'NOT_ESTABLISHED', 'SingleSnapshot' => 'SINGLE_SNAPSHOT', 'HostDefined' => 'HOST_DEFINED'],
            PageReadTransactionOutcomeEnum::class => ['NotStarted' => 'NOT_STARTED', 'NotOwned' => 'NOT_OWNED', 'Committed' => 'COMMITTED', 'RolledBack' => 'ROLLED_BACK', 'Unknown' => 'UNKNOWN'],
            PageReadConnectionObservationEnum::class => ['NotObserved' => 'NOT_OBSERVED', 'IdleObserved' => 'IDLE_OBSERVED', 'ActiveObserved' => 'ACTIVE_OBSERVED', 'Unconfirmed' => 'UNCONFIRMED'],
            PageReadHostActionEnum::class => ['None' => 'NONE', 'ResolveHostScope' => 'RESOLVE_HOST_SCOPE', 'StopAndReconcileConnection' => 'STOP_AND_RECONCILE_CONNECTION'],
            PageReadCleanupStatusEnum::class => ['NotNeeded' => 'NOT_NEEDED', 'Confirmed' => 'CONFIRMED', 'Unconfirmed' => 'UNCONFIRMED'],
            PageReadFailureStageEnum::class => [
                'Admission' => 'ADMISSION',
                'Preflight' => 'PREFLIGHT',
                'SetIsolation' => 'SET_ISOLATION',
                'Start' => 'START',
                'ConfirmStart' => 'CONFIRM_START',
                'Read' => 'READ',
                'CursorRelease' => 'CURSOR_RELEASE',
                'ConfirmBeforeEnd' => 'CONFIRM_BEFORE_END',
                'Commit' => 'COMMIT',
                'Rollback' => 'ROLLBACK',
                'ConfirmAfterEnd' => 'CONFIRM_AFTER_END',
                'Lifecycle' => 'LIFECYCLE',
            ],
        ];

        foreach ($expected as $enum => $cases) {
            self::assertSame('Maatify\PhpPersistence\Pagination\Enum', (new ReflectionClass($enum))->getNamespaceName());
            self::assertSame($cases, array_column($enum::cases(), 'value', 'name'), $enum);
        }
    }
}
