<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Error;
use JsonSerializable;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO as Evidence;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt as Bound;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use WeakReference;

/**
 * `PdoMatchedMutationOwner::failureOf()` and its evidence view (#132 S1-U2) at the public boundary.
 *
 * Every connection is a constructor-less native PDO: any driver access, even an attribute read, raises an Error.
 * A package refusal raised before that Error, and `failureOf()` itself, therefore prove structurally that no
 * driver interaction took place.
 */
final class PdoBoundMatchedMutationFailureEvidenceTest extends TestCase
{
    private static function pdo(): PDO
    {
        return (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
    }

    private static function plan(): Plan
    {
        return new Plan('s', 't', ['id' => Domain::integer(0, 999)], ['v']);
    }

    private static function failure(callable $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $failure) {
            return $failure;
        }
        self::fail('A failure was expected.');
    }

    public function testFailureOfIsNullBeforeTheRun(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();

        self::assertNull($owner->failureOf($attempt, new RuntimeException('nothing ran')), 'Before the run nothing exists to read.');
        self::assertNull($attempt->settlement());
    }

    public function testAnExternalAttributeReadThatThrewIsExternalAtItsExactSite(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $thrown = self::failure(fn() => $attempt->runByIdentity($pdo, self::plan(), 1, ['v' => 1]));

        self::assertInstanceOf(Error::class, $thrown);
        $evidence = $owner->failureOf($attempt, $thrown);
        self::assertInstanceOf(Evidence::class, $evidence);
        self::assertSame(Source::ExternalCallThrew, $evidence->source);
        self::assertSame(Site::AdmissionDriverAttribute, $evidence->site);
        self::assertNull($evidence->preCallErrorMode);
        self::assertNull($evidence->sqlState);
        self::assertNull($evidence->driverCode);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
        self::assertSame($attempt->settlement(), $evidence->settlement, 'The settlement is the same terminal object.');
        self::assertSame($evidence, $owner->failureOf($attempt, $thrown), 'The same immutable view is returned on every read.');
    }

    /** @return iterable<string, array{callable(PDO): array{mixed, array<array-key, mixed>, ?Ownership}, Site}> */
    public static function libraryRefusals(): iterable
    {
        yield 'explicit JoinHost' => [static fn(PDO $pdo): array => [1, ['v' => 1], Ownership::JoinHost], Site::AdmissionValidation];
        yield 'invalid identity' => [static fn(PDO $pdo): array => [null, ['v' => 1], null], Site::AdmissionValidation];
        yield 'invalid assignments' => [static fn(PDO $pdo): array => [1, ['nope' => 1], null], Site::AdmissionValidation];
    }

    /** @param callable(PDO): array{mixed, array<array-key, mixed>, ?Ownership} $arguments */
    #[\PHPUnit\Framework\Attributes\DataProvider('libraryRefusals')]
    public function testALibraryRefusalIsLibraryDetectedAtItsOwnCheck(callable $arguments, Site $site): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        [$identity, $assignments, $ownership] = $arguments($pdo);
        $thrown = self::failure(fn() => (new ReflectionMethod(Bound::class, 'runByIdentity'))->invoke($attempt, $pdo, self::plan(), $identity, $assignments, $ownership));

        self::assertInstanceOf(InvalidTransactionConfigurationException::class, $thrown);
        $evidence = $owner->failureOf($attempt, $thrown);
        self::assertSame(Source::LibraryDetected, $evidence?->source);
        self::assertSame($site, $evidence->site);
        self::assertNull($evidence->sqlState);
        self::assertFalse($evidence->verifiedTargetExecuteDuplicate);
    }

    public function testAForeignConnectionIsRefusedAsAnAuthorityCheck(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $thrown = self::failure(fn() => $attempt->runByIdentity(self::pdo(), self::plan(), 1, ['v' => 1]));

        $evidence = $owner->failureOf($attempt, $thrown);
        self::assertSame(Source::LibraryDetected, $evidence?->source);
        self::assertSame(Site::AdmissionAuthority, $evidence->site);
    }

    public function testOnlyTheExactFirstThrowableOfTheOwnAttemptMatches(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $first = self::failure(fn() => $attempt->runByIdentity($pdo, self::plan(), 1, ['v' => 1]));
        $evidence = $owner->failureOf($attempt, $first);
        self::assertNotNull($evidence);

        // Repeated call: refused without touching the first record.
        $repeat = self::failure(fn() => $attempt->runByIdentity($pdo, self::plan(), 1, ['v' => 1]));
        self::assertInstanceOf(TransactionLifecycleException::class, $repeat);
        self::assertNull($owner->failureOf($attempt, $repeat), 'A repeat refusal is not the first failure.');
        self::assertSame($evidence, $owner->failureOf($attempt, $first), 'The first record was not replaced.');

        // Wrapped, translated, similar but different.
        self::assertNull($owner->failureOf($attempt, new RuntimeException('translated', 0, $first)));
        self::assertNull($owner->failureOf($attempt, new Error('same class, other object')));
        self::assertNull($owner->failureOf($attempt, new Error($first->getMessage())));
    }

    public function testAForeignOwnerOrAForeignAttemptNeverMatches(): void
    {
        $pdoA = self::pdo();
        $pdoB = self::pdo();
        $ownerA = Owner::strictIdentity($pdoA);
        $ownerB = Owner::strictIdentity($pdoB);
        $attemptA = $ownerA->newAttempt();
        $attemptB = $ownerB->newAttempt();
        $failureA = self::failure(fn() => $attemptA->runByIdentity($pdoA, self::plan(), 1, ['v' => 1]));
        $failureB = self::failure(fn() => $attemptB->runByIdentity($pdoB, self::plan(), 1, ['v' => 1]));

        self::assertNotNull($ownerA->failureOf($attemptA, $failureA));
        self::assertNull($ownerB->failureOf($attemptA, $failureA), 'Another owner cannot read this attempt.');
        self::assertNull($ownerA->failureOf($attemptB, $failureB), 'This owner cannot read another owner\'s attempt.');
        self::assertNull($ownerA->failureOf($attemptA, $failureB), 'Another operation\'s Throwable is never matched.');
        self::assertNull($ownerA->failureOf($ownerA->newAttempt(), $failureA), 'A fresh attempt of this owner has no record.');
    }

    public function testAnAttemptThatNoOwnerIssuedHasNoEvidence(): void
    {
        $owner = Owner::strictIdentity(self::pdo());
        $bare = (new ReflectionClass(Bound::class))->newInstanceWithoutConstructor();

        self::assertNull($owner->failureOf($bare, new RuntimeException('x')));
    }

    public function testAnUnissuedOwnerKeepsItsLifecycleGuard(): void
    {
        $owner = (new ReflectionClass(Owner::class))->newInstanceWithoutConstructor();
        $attempt = Owner::strictIdentity(self::pdo())->newAttempt();

        $this->expectException(TransactionLifecycleException::class);
        $owner->failureOf($attempt, new RuntimeException('x'));
    }

    public function testTheRecordIsHistoricalAndNeedsNoConnectionNoIoAndNoLiveAuthority(): void
    {
        if (function_exists('xdebug_info') && in_array('develop', (array) xdebug_info('mode'), true)) {
            // Xdebug's develop mode collects call arguments into every Throwable trace, which keeps the PDO alive.
            // That is the known debugger boundary of this proof; run with XDEBUG_MODE=off (CI has no debugger).
            self::markTestSkipped('The Xdebug develop mode retains the connection through the Throwable trace.');
        }
        $previous = ini_set('zend.exception_ignore_args', '1');
        try {
            [$owner, $attempt, $first, $weakPdo] = (static function (): array {
                $pdo = self::pdo();
                $owner = Owner::strictIdentity($pdo);
                $attempt = $owner->newAttempt();
                $first = self::failure(fn() => $attempt->runByIdentity($pdo, self::plan(), 1, ['v' => 1]));

                return [$owner, $attempt, $first, WeakReference::create($pdo)];
            })();
            gc_collect_cycles();

            // The owner, the attempt and the first Throwable stay held; only the connection object is gone.
            self::assertNull($weakPdo->get(), 'The PDO object was actually collected.');
            // The constructor-less PDO raised an Error on any use, so this read performs no I/O and has no PDO to use.
            $evidence = $owner->failureOf($attempt, $first);
            self::assertNotNull($evidence);
            self::assertSame($evidence, $owner->failureOf($attempt, $first), 'Reading again is repeatable.');
            self::assertSame($attempt->settlement(), $evidence->settlement, 'The same exact receipt is still read.');
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '0' : $previous);
        }
    }

    public function testFailureOfReadsItsHistoryAfterTheCreatingScopeEndedWithTraceArgumentsDisabled(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '1');
        try {
            $owner = (static function (): array {
                $pdo = self::pdo();
                $owner = Owner::strictIdentity($pdo);
                $attempt = $owner->newAttempt();
                $first = self::failure(fn() => $attempt->runByIdentity($pdo, self::plan(), 1, ['v' => 1]));

                return [$owner, $attempt, $first];
            })();
            [$ownerObject, $attempt, $first] = $owner;
            gc_collect_cycles();

            self::assertNotNull($ownerObject->failureOf($attempt, $first));
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '0' : $previous);
        }
    }

    public function testTheViewIsFinalReadonlyDataOnlyWithTheExactApprovedFields(): void
    {
        $class = new ReflectionClass(Evidence::class);
        self::assertTrue($class->isFinal());
        self::assertTrue($class->isReadOnly());
        self::assertFalse($class->implementsInterface(JsonSerializable::class), 'No new serialization contract.');
        $expected = [
            'source' => Source::class,
            'site' => '?' . Site::class,
            'preCallErrorMode' => '?int',
            'sqlState' => '?string',
            'driverCode' => '?int',
            'verifiedTargetExecuteDuplicate' => 'bool',
            'settlement' => MatchedMutationSettlementDTO::class,
        ];
        self::assertSame($expected, self::fields($class));
        $constructor = $class->getConstructor();
        self::assertNotNull($constructor);
        self::assertSame(['source', 'site', 'preCallErrorMode', 'sqlState', 'driverCode', 'verifiedTargetExecuteDuplicate', 'settlement'], array_map(static fn($p): string => $p->getName(), $constructor->getParameters()));
        self::assertSame([], array_map(static fn(ReflectionMethod $m): string => $m->getName(), array_filter($class->getMethods(), static fn(ReflectionMethod $m): bool => $m->getName() !== '__construct')));
    }

    /**
     * @param ReflectionClass<Evidence> $class
     *
     * @return array<string, string>
     */
    private static function fields(ReflectionClass $class): array
    {
        $fields = [];
        foreach ($class->getProperties() as $property) {
            self::assertTrue($property->isPublic());
            self::assertTrue($property->isReadOnly());
            $type = $property->getType();
            self::assertInstanceOf(ReflectionNamedType::class, $type);
            $fields[$property->getName()] = ($type->allowsNull() ? '?' : '') . $type->getName();
        }

        return $fields;
    }

    public function testTheEnumsAreStringBackedWithTheApprovedValuesAndNoExtraSite(): void
    {
        self::assertSame(['LIBRARY_DETECTED', 'DRIVER_RETURNED_FAILURE', 'EXTERNAL_CALL_THREW', 'UNATTRIBUTED'], array_map(static fn(Source $s): string => $s->value, Source::cases()));
        $names = array_map(static fn(Site $s): string => $s->name, Site::cases());
        $expectedNames = [
            'AdmissionValidation',
            'AdmissionAuthority',
            'AdmissionDriverAttribute',
            'AdmissionEligibility',
            'AuthorityGate',
            'SessionProbeQuery',
            'SessionProbeFetch',
            'SessionProbeErrorCode',
            'SessionProbeCursorRelease',
            'SessionProbeValidation',
            'SessionProbeAttribute',
            'SessionProbeActivity',
            'TargetReadPrepare',
            'TargetReadBind',
            'TargetReadExecute',
            'TargetReadFetch',
            'TargetReadErrorCode',
            'TargetReadAttribute',
            'TargetReadCursorRelease',
            'TargetReadValidation',
            'TargetUpdatePrepare',
            'TargetUpdateBind',
            'TargetUpdateErrorMode',
            'TargetUpdateExecute',
            'TargetUpdateRowCount',
            'TargetUpdateCursorRelease',
            'DiagnosticPrepare',
            'DiagnosticExecute',
            'DiagnosticFetch',
            'DiagnosticErrorCode',
            'DiagnosticCursorRelease',
            'DiagnosticValidation',
            'TransactionControl',
            'Confirmation',
            'TerminalHandoff',
        ];
        self::assertSame($expectedNames, $names);
        foreach (Site::cases() as $case) {
            self::assertSame(strtoupper((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $case->name)), $case->value, 'The value is the UPPER_SNAKE_CASE of the case.');
        }
    }

    public function testNoPublicEvidenceGetterOrResetIsAddedToTheAttempt(): void
    {
        $methods = array_map(static fn(ReflectionMethod $m): string => $m->getName(), (new ReflectionClass(Bound::class))->getMethods(ReflectionMethod::IS_PUBLIC));
        sort($methods);
        self::assertSame(['__serialize', '__unserialize', 'runByIdentity', 'runByIntegerLookup', 'settlement'], $methods);
        self::assertFalse((new ReflectionProperty(Bound::class, 'terminal'))->isPublic());
    }

    public function testANewerOwnerNeverReadsTheHistoryOfAnEarlierOwnerAfterItIsGone(): void
    {
        $pdo = self::pdo();
        $owner = Owner::strictIdentity($pdo);
        $attempt = $owner->newAttempt();
        $first = self::failure(fn() => $attempt->runByIdentity($pdo, self::plan(), 1, ['v' => 1]));
        unset($owner);
        gc_collect_cycles();

        $second = Owner::strictIdentity(self::pdo());
        self::assertNull($second->failureOf($attempt, $first), 'A different owner of any connection cannot read the first owner\'s attempt.');
    }
}
