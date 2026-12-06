<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Closure;
use LogicException;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as IdentityPlan;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO as Settlement;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;

/**
 * Lifecycle policy of the matched mutation attempt (#136 U2): default (published LogicException) versus the
 * withLifecycleFailures() and withGuardedNonStrict() profiles (TransactionLifecycleException).
 *
 * The first call of each case is refused at admission by an invalid key or identity, so no real connection is
 * needed and the receipt is the real NoAccess receipt. The PDO is a constructor-less native object: any driver
 * access would raise an Error instead of the expected lifecycle refusal.
 */
final class PdoSafeMatchedMutationAttemptLifecycleTest extends TestCase
{
    /**
     * Serialized bytes produced by the actual released classes (tags v1.0.0 and v1.1.0, identical in both) for a fresh
     * attempt and for an attempt consumed by run() with a non positive key (receipt NoAccess/Admission).
     */
    private const string RELEASED_FRESH = 'Tzo3NToiTWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxSZXBvc2l0b3J5XFBkb1NhZmVNYXRjaGVkTXV0YXRpb25BdHRlbXB0IjoyOntzOjg0OiIATWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxSZXBvc2l0b3J5XFBkb1NhZmVNYXRjaGVkTXV0YXRpb25BdHRlbXB0AHN0YXJ0ZWQiO2I6MDtzOjg0OiIATWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxSZXBvc2l0b3J5XFBkb1NhZmVNYXRjaGVkTXV0YXRpb25BdHRlbXB0AHJlY2VpcHQiO047fQ==';
    private const string RELEASED_CONSUMED = 'Tzo3NToiTWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxSZXBvc2l0b3J5XFBkb1NhZmVNYXRjaGVkTXV0YXRpb25BdHRlbXB0IjoyOntzOjg0OiIATWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxSZXBvc2l0b3J5XFBkb1NhZmVNYXRjaGVkTXV0YXRpb25BdHRlbXB0AHN0YXJ0ZWQiO2I6MTtzOjg0OiIATWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxSZXBvc2l0b3J5XFBkb1NhZmVNYXRjaGVkTXV0YXRpb25BdHRlbXB0AHJlY2VpcHQiO086Njc6Ik1hYXRpZnlcUGhwUGVyc2lzdGVuY2VcVHJhbnNhY3Rpb25cRFRPXE1hdGNoZWRNdXRhdGlvblNldHRsZW1lbnREVE8iOjY6e3M6MTY6Im9wZXJhdGlvbk91dGNvbWUiO0U6ODI6Ik1hYXRpZnlcUGhwUGVyc2lzdGVuY2VcVHJhbnNhY3Rpb25cRW51bVxNYXRjaGVkTXV0YXRpb25PcGVyYXRpb25PdXRjb21lRW51bTpOb3RSdW4iO3M6MTg6InRyYW5zYWN0aW9uT3V0Y29tZSI7RTo4OToiTWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxFbnVtXE1hdGNoZWRNdXRhdGlvblRyYW5zYWN0aW9uT3V0Y29tZUVudW06Tm90T2JzZXJ2ZWQiO3M6MTE6ImRpc3Bvc2l0aW9uIjtFOjc5OiJNYWF0aWZ5XFBocFBlcnNpc3RlbmNlXFRyYW5zYWN0aW9uXEVudW1cTWF0Y2hlZE11dGF0aW9uRGlzcG9zaXRpb25FbnVtOk5vQWNjZXNzIjtzOjEyOiJmYWlsdXJlU3RhZ2UiO0U6ODE6Ik1hYXRpZnlcUGhwUGVyc2lzdGVuY2VcVHJhbnNhY3Rpb25cRW51bVxNYXRjaGVkTXV0YXRpb25GYWlsdXJlU3RhZ2VFbnVtOkFkbWlzc2lvbiI7czo4OiJzcWxTdGF0ZSI7TjtzOjEwOiJkcml2ZXJDb2RlIjtOO319';

    /**
     * Serialized bytes of the unpublished pre-U2 D1 class (main at 89bbffb, guardedNonStrict set, no lifecycleFailures
     * field) for a fresh attempt and one consumed by run() with a non positive key. Intermediate candidate evidence
     * only, not a published compatibility promise.
     */
    private const string BASE_D1_FRESH = 'Tzo3NToiTWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxSZXBvc2l0b3J5XFBkb1NhZmVNYXRjaGVkTXV0YXRpb25BdHRlbXB0IjozOntzOjg0OiIATWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxSZXBvc2l0b3J5XFBkb1NhZmVNYXRjaGVkTXV0YXRpb25BdHRlbXB0AHN0YXJ0ZWQiO2I6MDtzOjkzOiIATWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxSZXBvc2l0b3J5XFBkb1NhZmVNYXRjaGVkTXV0YXRpb25BdHRlbXB0AGd1YXJkZWROb25TdHJpY3QiO2I6MTtzOjg0OiIATWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxSZXBvc2l0b3J5XFBkb1NhZmVNYXRjaGVkTXV0YXRpb25BdHRlbXB0AHJlY2VpcHQiO047fQ==';
    private const string BASE_D1_CONSUMED = 'Tzo3NToiTWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxSZXBvc2l0b3J5XFBkb1NhZmVNYXRjaGVkTXV0YXRpb25BdHRlbXB0IjozOntzOjg0OiIATWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxSZXBvc2l0b3J5XFBkb1NhZmVNYXRjaGVkTXV0YXRpb25BdHRlbXB0AHN0YXJ0ZWQiO2I6MTtzOjkzOiIATWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxSZXBvc2l0b3J5XFBkb1NhZmVNYXRjaGVkTXV0YXRpb25BdHRlbXB0AGd1YXJkZWROb25TdHJpY3QiO2I6MTtzOjg0OiIATWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxSZXBvc2l0b3J5XFBkb1NhZmVNYXRjaGVkTXV0YXRpb25BdHRlbXB0AHJlY2VpcHQiO086Njc6Ik1hYXRpZnlcUGhwUGVyc2lzdGVuY2VcVHJhbnNhY3Rpb25cRFRPXE1hdGNoZWRNdXRhdGlvblNldHRsZW1lbnREVE8iOjY6e3M6MTY6Im9wZXJhdGlvbk91dGNvbWUiO0U6ODI6Ik1hYXRpZnlcUGhwUGVyc2lzdGVuY2VcVHJhbnNhY3Rpb25cRW51bVxNYXRjaGVkTXV0YXRpb25PcGVyYXRpb25PdXRjb21lRW51bTpOb3RSdW4iO3M6MTg6InRyYW5zYWN0aW9uT3V0Y29tZSI7RTo4OToiTWFhdGlmeVxQaHBQZXJzaXN0ZW5jZVxUcmFuc2FjdGlvblxFbnVtXE1hdGNoZWRNdXRhdGlvblRyYW5zYWN0aW9uT3V0Y29tZUVudW06Tm90T2JzZXJ2ZWQiO3M6MTE6ImRpc3Bvc2l0aW9uIjtFOjc5OiJNYWF0aWZ5XFBocFBlcnNpc3RlbmNlXFRyYW5zYWN0aW9uXEVudW1cTWF0Y2hlZE11dGF0aW9uRGlzcG9zaXRpb25FbnVtOk5vQWNjZXNzIjtzOjEyOiJmYWlsdXJlU3RhZ2UiO0U6ODE6Ik1hYXRpZnlcUGhwUGVyc2lzdGVuY2VcVHJhbnNhY3Rpb25cRW51bVxNYXRjaGVkTXV0YXRpb25GYWlsdXJlU3RhZ2VFbnVtOkFkbWlzc2lvbiI7czo4OiJzcWxTdGF0ZSI7TjtzOjEwOiJkcml2ZXJDb2RlIjtOO319';

    private static function pdo(): PDO
    {
        return (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
    }

    /** Mixed at runtime, like the entry point's own contract: an invalid identity would be refused at admission. */
    private static function invalidIdentity(): mixed
    {
        return null;
    }

    private static function isNativeLogic(Throwable $failure): bool
    {
        return $failure instanceof LogicException;
    }

    private static function legacyPlan(): Plan
    {
        return new Plan('business', 'items', 'id', ['status']);
    }

    private static function identityPlan(): IdentityPlan
    {
        return new IdentityPlan('business', 'rules', ['id' => Domain::integer(1, 100)], ['effect']);
    }

    /** @return array<string, Closure(): Attempt> */
    private static function profiles(): array
    {
        return [
            'default' => static fn(): Attempt => new Attempt(),
            'lifecycle' => static fn(): Attempt => Attempt::withLifecycleFailures(),
            'guarded' => static fn(): Attempt => Attempt::withGuardedNonStrict(),
        ];
    }

    /** @return iterable<string, array{string, bool, string}> name, expectsPackageRefusal, firstEntry */
    public static function matrix(): iterable
    {
        foreach (['default' => false, 'lifecycle' => true, 'guarded' => true] as $profile => $package) {
            foreach (['run', 'identity'] as $first) {
                yield "$profile first $first" => [$profile, $package, $first];
            }
        }
    }

    /** First call fails at admission with the real NoAccess receipt, before any driver access. */
    private static function consume(Attempt $attempt, string $entry): Settlement
    {
        try {
            if ($entry === 'run') {
                $attempt->run(self::pdo(), self::legacyPlan(), 0, ['status' => 'paid'], Ownership::Owned);
            } else {
                $attempt->runByIdentity(self::pdo(), self::identityPlan(), 0, ['effect' => 'deny']);
            }
            self::fail('The first call must be refused at admission.');
        } catch (InvalidTransactionConfigurationException $e) {
            unset($e);
        }
        $receipt = $attempt->settlement();
        self::assertInstanceOf(Settlement::class, $receipt);
        self::assertSame(Disposition::NoAccess, $receipt->disposition);

        return $receipt;
    }

    /** @return list<Closure(Attempt, PDO): mixed> */
    private static function entries(): array
    {
        return [
            static fn(Attempt $a, PDO $p): bool => $a->run($p, self::legacyPlan(), 7, ['status' => 'paid'], Ownership::Owned),
            static fn(Attempt $a, PDO $p): bool => $a->runByIdentity($p, self::identityPlan(), 7, ['effect' => 'deny']),
        ];
    }

    /** @param Closure(Attempt, PDO): mixed $entry */
    private static function assertRefused(Attempt $attempt, Closure $entry, bool $package, Settlement $receipt): void
    {
        $pdo = self::pdo();
        try {
            $entry($attempt, $pdo);
            self::fail('A started attempt must refuse before any work.');
        } catch (Throwable $refusal) {
            if ($package) {
                self::assertInstanceOf(TransactionLifecycleException::class, $refusal);
                self::assertInstanceOf(SystemMaatifyException::class, $refusal);
                self::assertInstanceOf(PhpPersistenceExceptionInterface::class, $refusal);
                self::assertFalse(self::isNativeLogic($refusal), 'The package refusal is not a native LogicException.');
            } else {
                self::assertSame(LogicException::class, $refusal::class);
                self::assertNotInstanceOf(PhpPersistenceExceptionInterface::class, $refusal);
            }
            self::assertSame('A matched mutation attempt can only be started once.', $refusal->getMessage());
        }
        self::assertSame($receipt, $attempt->settlement(), 'The first receipt object is unchanged.');
        // A constructor-less PDO would raise an Error on any driver access; the invalid-input test covers validation order.
        self::assertFalse(TransactionConnectionClaim::exists($pdo), 'The refused call recorded no claim for its PDO.');
    }

    #[DataProvider('matrix')]
    public function testRepeatAndCrossEntryRefusalsFollowTheInstanceProfile(string $profile, bool $package, string $first): void
    {
        $attempt = self::profiles()[$profile]();
        $receipt = self::consume($attempt, $first);
        foreach (self::entries() as $entry) {
            self::assertRefused($attempt, $entry, $package, $receipt);
        }
    }

    /** Observes: for the two corrected profiles only, refusal wins over invalid input on both entries and the first receipt object stays; the default is covered by other cases. */
    public function testRefusalPrecedesInputValidationAndKeepsTheFirstReceiptForBothCorrectedProfiles(): void
    {
        foreach (['lifecycle', 'guarded'] as $profile) {
            $attempt = self::profiles()[$profile]();
            $receipt = self::consume($attempt, 'identity');
            // An invalid key and an invalid identity are never examined once the attempt is consumed.
            foreach ([
                static fn(): bool => $attempt->run(self::pdo(), self::legacyPlan(), -5, [], Ownership::Owned),
                // @phpstan-ignore argument.type (An invalid identity must be refused or ignored, never coerced.)
                static fn(): bool => $attempt->runByIdentity(self::pdo(), self::identityPlan(), self::invalidIdentity(), []),
            ] as $call) {
                try {
                    $call();
                    self::fail('Refusal expected.');
                } catch (TransactionLifecycleException) {
                    self::assertSame($receipt, $attempt->settlement());
                }
            }
        }
    }

    public function testLegacyHandlerCatchesOnlyTheDefaultWhileTheMarkerCatchesBothNewProfiles(): void
    {
        $caught = [];
        foreach (['default', 'lifecycle', 'guarded'] as $name) {
            $attempt = self::profiles()[$name]();
            self::consume($attempt, 'run');
            try {
                $attempt->runByIdentity(self::pdo(), self::identityPlan(), 7, ['effect' => 'deny']);
            } catch (LogicException) {
                $caught[$name] = 'legacy';
            } catch (PhpPersistenceExceptionInterface) {
                $caught[$name] = 'marker';
            }
        }
        self::assertSame(['default' => 'legacy', 'lifecycle' => 'marker', 'guarded' => 'marker'], $caught);
    }

    public function testFactoriesAreIndependentFreshAdditiveSelections(): void
    {
        $class = new ReflectionClass(Attempt::class);
        foreach (['withLifecycleFailures', 'withGuardedNonStrict'] as $name) {
            $factory = $class->getMethod($name);
            self::assertTrue($factory->isStatic() && $factory->isPublic());
            self::assertSame([], $factory->getParameters());
            self::assertContains((string) $factory->getReturnType(), ['self', Attempt::class]);
            self::assertNotSame(Attempt::{$name}(), Attempt::{$name}());
            self::assertNull(Attempt::{$name}()->settlement());
        }
        // No public mode control other than the two factories and the published members.
        $public = array_map(static fn(ReflectionMethod $m): string => $m->getName(), $class->getMethods(ReflectionMethod::IS_PUBLIC));
        sort($public);
        self::assertSame(['__construct', 'run', 'runByIdentity', 'settlement', 'withGuardedNonStrict', 'withLifecycleFailures'], $public);
        self::assertSame([], $class->getProperties(ReflectionProperty::IS_PUBLIC));
    }

    /** Observes run() and runByIdentity() names, parameter names, return types (both bool), the identity ownership default, class finality and the zero-argument constructor only; the full published shape is covered by the regression classes. */
    public function testParameterNamesDefaultsReturnTypesAndFinalityAreRetained(): void
    {
        $run = new ReflectionMethod(Attempt::class, 'run');
        self::assertSame(['pdo', 'plan', 'key', 'assignments', 'ownership'], array_map(static fn($p) => $p->getName(), $run->getParameters()));
        self::assertSame('bool', (string) $run->getReturnType());
        $identity = new ReflectionMethod(Attempt::class, 'runByIdentity');
        self::assertSame(['pdo', 'plan', 'identity', 'assignments', 'ownership'], array_map(static fn($p) => $p->getName(), $identity->getParameters()));
        self::assertSame('bool', (string) $identity->getReturnType());
        self::assertNull($identity->getParameters()[4]->getDefaultValue());
        self::assertTrue((new ReflectionClass(Attempt::class))->isFinal());
        $constructor = (new ReflectionClass(Attempt::class))->getConstructor();
        self::assertNotNull($constructor);
        self::assertSame(0, $constructor->getNumberOfParameters());
    }

    public function testRepeatedConstructorCallNeverResetsStateOrEitherFlag(): void
    {
        foreach (['default' => false, 'lifecycle' => true, 'guarded' => true] as $profile => $package) {
            $fresh = self::profiles()[$profile]();
            $flags = self::flags($fresh);
            $fresh->__construct();
            self::assertSame($flags, self::flags($fresh));
            self::assertNull($fresh->settlement());
            // It is still fresh: it admits one first call (refused at admission here), then keeps its refusal policy.
            $freshReceipt = self::consume($fresh, 'run');
            self::assertSame($flags, self::flags($fresh));
            foreach (self::entries() as $entry) {
                self::assertRefused($fresh, $entry, $package, $freshReceipt);
            }

            $attempt = self::profiles()[$profile]();
            $receipt = self::consume($attempt, 'run');
            $attempt->__construct();
            self::assertSame($flags, self::flags($attempt), 'Neither flag is reset, so no guarded or lifecycle opt-in disappears.');
            self::assertSame($receipt, $attempt->settlement());
            foreach (self::entries() as $entry) {
                self::assertRefused($attempt, $entry, $package, $receipt);
            }
        }
    }

    public function testConstructorlessAllocationIsTheDefaultLegacyAttempt(): void
    {
        $attempt = (new ReflectionClass(Attempt::class))->newInstanceWithoutConstructor();
        $receipt = self::consume($attempt, 'run');
        self::assertRefused($attempt, self::entries()[0], false, $receipt);
        self::assertSame([false, false], self::flags($attempt));
    }

    /** @return array{bool, bool} guardedNonStrict, lifecycleFailures */
    private static function flags(Attempt $attempt): array
    {
        return [
            (bool) (new ReflectionProperty(Attempt::class, 'guardedNonStrict'))->getValue($attempt),
            (bool) (new ReflectionProperty(Attempt::class, 'lifecycleFailures'))->getValue($attempt),
        ];
    }

    public function testProfilesSelectExactlyTheirPolicyAndNothingElse(): void
    {
        self::assertSame([false, false], self::flags(new Attempt()));
        self::assertSame([false, true], self::flags(Attempt::withLifecycleFailures()));
        self::assertSame([true, true], self::flags(Attempt::withGuardedNonStrict()));
    }

    #[DataProvider('matrix')]
    public function testCloneKeepsPolicyReceiptAndConsumption(string $profile, bool $package, string $first): void
    {
        $attempt = self::profiles()[$profile]();
        $receipt = self::consume($attempt, $first);
        $clone = clone($attempt);
        foreach (self::entries() as $entry) {
            self::assertRefused($clone, $entry, $package, $receipt);
        }
        self::assertSame(self::flags($attempt), self::flags($clone));
    }

    #[DataProvider('freshProfiles')]
    public function testFreshCloneKeepsFlagsAndIsAnIndependentAttempt(string $profile): void
    {
        $package = $profile !== 'default';
        $original = self::profiles()[$profile]();
        $clone = clone($original);
        self::assertNotSame($original, $clone);
        self::assertSame(self::flags($original), self::flags($clone));
        self::assertNull($clone->settlement());
        $cloneReceipt = self::consume($clone, 'run');
        // Consuming the clone does not consume the original, and a clone is no reset of a consumed object.
        self::assertNull($original->settlement());
        $originalReceipt = self::consume($original, 'identity');
        self::assertNotSame($cloneReceipt, $originalReceipt);
        foreach (self::entries() as $entry) {
            self::assertRefused($clone, $entry, $package, $cloneReceipt);
            self::assertRefused($original, $entry, $package, $originalReceipt);
        }
    }

    #[DataProvider('matrix')]
    public function testSupportedRoundTripKeepsPolicyReceiptAndConsumption(string $profile, bool $package, string $first): void
    {
        $attempt = self::profiles()[$profile]();
        self::consume($attempt, $first);
        $restored = unserialize(serialize($attempt));
        self::assertInstanceOf(Attempt::class, $restored);
        self::assertSame(self::flags($attempt), self::flags($restored));
        $receipt = $restored->settlement();
        self::assertEquals($attempt->settlement(), $receipt);
        self::assertInstanceOf(Settlement::class, $receipt);
        foreach (self::entries() as $entry) {
            self::assertRefused($restored, $entry, $package, $receipt);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function freshProfiles(): iterable
    {
        yield 'default' => ['default'];
        yield 'lifecycle' => ['lifecycle'];
        yield 'guarded' => ['guarded'];
    }

    #[DataProvider('freshProfiles')]
    public function testFreshRestoredAttemptStaysFreshWithItsOwnProfile(string $profile): void
    {
        $original = self::profiles()[$profile]();
        $restored = unserialize(serialize($original));
        self::assertInstanceOf(Attempt::class, $restored);
        self::assertNull($restored->settlement());
        self::assertSame(self::flags($original), self::flags($restored));
        // Still fresh: its first call reaches admission instead of a lifecycle refusal, then it is consumed with its profile.
        $receipt = self::consume($restored, 'run');
        self::assertRefused($restored, self::entries()[1], $profile !== 'default', $receipt);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function releasedPayloads(): iterable
    {
        yield 'v1.0.0 and v1.1.0 fresh' => [self::RELEASED_FRESH, false];
        yield 'v1.0.0 and v1.1.0 consumed' => [self::RELEASED_CONSUMED, true];
    }

    #[DataProvider('releasedPayloads')]
    public function testActualReleasedPayloadsRestoreWithLegacyDefaultsAndNoUninitializedField(string $payload, bool $consumed): void
    {
        $bytes = base64_decode($payload, true);
        self::assertIsString($bytes);
        self::assertStringNotContainsString('lifecycleFailures', $bytes);
        self::assertStringNotContainsString('guardedNonStrict', $bytes);
        $restored = unserialize($bytes);
        self::assertInstanceOf(Attempt::class, $restored);
        // Missing new fields keep the legacy defaults: neither profile is opted in and no property is uninitialized.
        self::assertSame([false, false], self::flags($restored));
        if (!$consumed) {
            self::assertNull($restored->settlement());
            $receipt = self::consume($restored, 'identity');
            self::assertRefused($restored, self::entries()[0], false, $receipt);

            return;
        }
        $receipt = $restored->settlement();
        self::assertInstanceOf(Settlement::class, $receipt);
        self::assertSame(Disposition::NoAccess, $receipt->disposition);
        foreach (self::entries() as $entry) {
            self::assertRefused($restored, $entry, false, $receipt);
        }
        // Re-serializing a restored legacy object is a no-surprise round trip into the current shape, still legacy.
        $again = unserialize(serialize($restored));
        self::assertInstanceOf(Attempt::class, $again);
        self::assertSame([false, false], self::flags($again));
        $againReceipt = $again->settlement();
        self::assertInstanceOf(Settlement::class, $againReceipt);
        self::assertSame(
            ['NotRun', 'NotObserved', 'NoAccess', 'Admission', null, null],
            [$againReceipt->operationOutcome->name, $againReceipt->transactionOutcome->name, $againReceipt->disposition->name, $againReceipt->failureStage?->name, $againReceipt->sqlState, $againReceipt->driverCode],
        );
        foreach (self::entries() as $entry) {
            self::assertRefused($again, $entry, false, $againReceipt);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function intermediateGuardedPayloads(): iterable
    {
        yield 'fresh' => [self::BASE_D1_FRESH, false];
        yield 'consumed' => [self::BASE_D1_CONSUMED, true];
    }

    /** Candidate-only boundary: a legitimately serialized pre-U2 guarded object keeps non-strict admission AND the corrected refusal. */
    #[DataProvider('intermediateGuardedPayloads')]
    public function testIntermediatePreU2GuardedStateRefusesWithThePackageTypeWhileStayingGuarded(string $payload, bool $consumed): void
    {
        $bytes = base64_decode($payload, true);
        self::assertIsString($bytes);
        self::assertStringContainsString('guardedNonStrict', $bytes);
        self::assertStringNotContainsString('lifecycleFailures', $bytes);
        $restored = unserialize($bytes);
        self::assertInstanceOf(Attempt::class, $restored);
        // guardedNonStrict survives; the absent field takes its class default and does not contradict the guarded invariant.
        self::assertSame([true, false], self::flags($restored));
        $receipt = $consumed ? $restored->settlement() : self::consume($restored, 'run');
        self::assertInstanceOf(Settlement::class, $receipt);
        self::assertSame(Disposition::NoAccess, $receipt->disposition);
        foreach (self::entries() as $entry) {
            self::assertRefused($restored, $entry, true, $receipt);
        }
    }

    public function testDeprecationMarkerIsOnTheConstructorOnly(): void
    {
        $class = new ReflectionClass(Attempt::class);
        self::assertStringNotContainsString('@deprecated', (string) $class->getDocComment());
        foreach ($class->getMethods() as $method) {
            $marked = str_contains((string) $method->getDocComment(), '@deprecated');
            self::assertSame($method->getName() === '__construct', $marked, $method->getName() . ' deprecation marker');
        }
        self::assertStringContainsString('DEP-002', (string) $class->getConstructor()?->getDocComment());
    }
}
