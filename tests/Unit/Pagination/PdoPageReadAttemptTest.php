<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Pagination;

use Error;
use LogicException;
use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\Enum\PageReadFailureStageEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadScopeEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadTransactionOutcomeEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConsistencyEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadConnectionObservationEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadHostActionEnum;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\Exception\InvalidPaginationQueryException;
use Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException;
use Maatify\PhpPersistence\Pagination\Exception\SnapshotPaginationException;
use Maatify\PhpPersistence\Pagination\Repository\PageReadEvidence;
use Maatify\PhpPersistence\Pagination\Repository\PaginationStatement;
use Maatify\PhpPersistence\Pagination\Repository\PdoPageReadAttempt;
use Maatify\PhpPersistence\Pagination\Repository\SnapshotReadResources;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;
use Maatify\PhpPersistence\Tests\Support\Pagination\PageReadFalseCloseStatement;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SensitiveParameterValue;
use Throwable;

final class PdoPageReadAttemptTest extends TestCase
{
    public function testSubclassIsRefusedBeforeAnyDriverCallAndTheAttemptIsConsumed(): void
    {
        // An uninitialized subclass would fail on any driver call: refusal must come first.
        $subclass = new class extends PDO {
            public function __construct() {}
        };
        $attempt = new PdoPageReadAttempt();
        $before = $attempt->settlement();
        self::assertNull($before);

        $failure = $this->thrownBy(fn() => $this->runPage($attempt, $subclass));

        self::assertInstanceOf(InvalidPaginationQueryException::class, $failure);
        $receipt = $attempt->settlement();
        self::assertNotNull($receipt);
        self::assertSame([
            'scope' => 'NOT_ADMITTED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => 'NOT_STARTED',
            'connectionObservation' => 'NOT_OBSERVED',
            'hostAction' => 'NONE',
            'failureStage' => 'ADMISSION',
            'cleanupStatus' => 'NOT_NEEDED',
            'failureSqlState' => null,
            'failureDriverCode' => null,
            'cleanupFailureStage' => null,
            'cleanupSqlState' => null,
            'cleanupDriverCode' => null,
        ], $receipt->jsonSerialize());

        $second = $this->thrownBy(fn() => $this->runPage($attempt, $subclass));
        self::assertInstanceOf(LogicException::class, $second);
        self::assertSame($receipt, $attempt->settlement(), 'A rejected repeat never overwrites the receipt.');
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testAnotherDriverIsRefusedWithoutDriverFramesInTheTrace(): void
    {
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $attempt = new PdoPageReadAttempt();
            $failure = $this->thrownBy(fn() => $this->runPage($attempt, new PDO('sqlite::memory:')));
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }

        self::assertInstanceOf(InvalidPaginationQueryException::class, $failure);
        self::assertSame(PageReadFailureStageEnum::Admission, $attempt->settlement()?->failureStage);
        foreach ($failure->getTrace() as $frame) {
            if (! str_starts_with($frame['class'] ?? '', 'Maatify\\PhpPersistence\\Pagination\\')) {
                continue;
            }
            foreach ($frame['args'] ?? [] as $argument) {
                $value = $argument instanceof SensitiveParameterValue ? $argument->getValue() : $argument;
                self::assertNotInstanceOf(PDO::class, $value, $frame['function']);
                self::assertNotInstanceOf(PDOStatement::class, $value, $frame['function']);
            }
        }
    }

    public function testCloneAndSerializationAreRejected(): void
    {
        $attempt = new PdoPageReadAttempt();

        self::assertInstanceOf(Error::class, $this->thrownBy(static fn() => clone($attempt)));
        self::assertInstanceOf(LogicException::class, $this->thrownBy(static fn() => serialize($attempt)));
        self::assertInstanceOf(LogicException::class, $this->thrownBy(static fn() => unserialize('O:' . strlen(PdoPageReadAttempt::class) . ':"' . PdoPageReadAttempt::class . '":0:{}')));
        self::assertNull($attempt->settlement());
    }

    public function testResourcesKeepC1ExceptionsByDefaultAndMapForOtherCapabilities(): void
    {
        $statement = $this->closeFailingStatement();
        $default = new SnapshotReadResources();
        $default->track($statement);
        self::assertTrue($default->isOutstanding());
        self::assertInstanceOf(SnapshotPaginationException::class, $this->thrownBy(static fn() => $default->release()));
        self::assertTrue($default->isOutstanding(), 'A failed release stays outstanding.');
        self::assertInstanceOf(SnapshotPaginationException::class, $this->thrownBy(static fn() => $default->release()), 'A second release is not attempted.');

        $mapped = new SnapshotReadResources(static fn(string $message): Throwable => new PaginationExecutionException($message));
        $mapped->track($this->closeFailingStatement());
        self::assertInstanceOf(PaginationExecutionException::class, $this->thrownBy(static fn() => $mapped->release()));
        self::assertInstanceOf(PaginationExecutionException::class, $this->thrownBy(fn() => $mapped->track($this->closeFailingStatement())));
    }

    public function testAcknowledgedEndIsMonotonicAndAStartedScopeIsNeverReportedAsNotStarted(): void
    {
        $evidence = new PageReadEvidence();
        $evidence->scope(PageReadScopeEnum::Owned);
        $evidence->startSent();
        $evidence->enter(PageReadFailureStageEnum::Commit);
        $evidence->acknowledged(PageReadTransactionOutcomeEnum::Committed);
        $evidence->enter(PageReadFailureStageEnum::ConfirmAfterEnd);
        $evidence->failed(new PDOException('lost'));
        $evidence->finish(PageReadConsistencyEnum::NotEstablished, PageReadConnectionObservationEnum::Unconfirmed, PageReadHostActionEnum::StopAndReconcileConnection);
        self::assertSame(PageReadTransactionOutcomeEnum::Committed, $evidence->settle()->transactionOutcome);

        $started = new PageReadEvidence();
        $started->scope(PageReadScopeEnum::Owned);
        $started->startSent();
        $started->enter(PageReadFailureStageEnum::Start);
        $started->failed(new RuntimeException('start lost'));
        $started->finish(PageReadConsistencyEnum::NotEstablished, PageReadConnectionObservationEnum::Unconfirmed, PageReadHostActionEnum::StopAndReconcileConnection);
        self::assertSame(PageReadTransactionOutcomeEnum::Unknown, $started->settle()->transactionOutcome);
    }

    public function testDriverFactsAreCapturedOnlyWhenWellFormed(): void
    {
        $driver = new PDOException('driver');
        $driver->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
        $evidence = new PageReadEvidence();
        $evidence->failed($driver);
        $evidence->cleanupFailed(PageReadFailureStageEnum::Rollback, new RuntimeException('library'), ['00000', 0]);
        $receipt = $evidence->settle();

        self::assertSame(['HY000', 2006], [$receipt->failureSqlState, $receipt->failureDriverCode]);
        self::assertSame([null, null], [$receipt->cleanupSqlState, $receipt->cleanupDriverCode], 'No code is invented from a success state.');
        self::assertSame(PageReadFailureStageEnum::Rollback, $receipt->cleanupFailureStage);
    }

    public function testUnfinishedAttemptGetsAConservativeReceipt(): void
    {
        $evidence = new PageReadEvidence();
        $evidence->scope(PageReadScopeEnum::Owned);
        $evidence->startSent();
        $evidence->enter(PageReadFailureStageEnum::Read);

        self::assertSame([
            'scope' => 'OWNED',
            'consistency' => 'NOT_ESTABLISHED',
            'transactionOutcome' => 'UNKNOWN',
            'connectionObservation' => 'UNCONFIRMED',
            'hostAction' => 'STOP_AND_RECONCILE_CONNECTION',
            'failureStage' => 'READ',
            'cleanupStatus' => 'UNCONFIRMED',
            'failureSqlState' => null,
            'failureDriverCode' => null,
            'cleanupFailureStage' => null,
            'cleanupSqlState' => null,
            'cleanupDriverCode' => null,
        ], $evidence->settle()->jsonSerialize());
    }

    private function closeFailingStatement(): PaginationStatement
    {
        $statement = (new \ReflectionClass(PageReadFalseCloseStatement::class))->newInstanceWithoutConstructor();

        return new PaginationStatement($statement);
    }

    private function runPage(PdoPageReadAttempt $attempt, PDO $pdo): void
    {
        $attempt->run(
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
