<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression;

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as IdentityPlan;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan as LegacyPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO as Settlement;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SensitiveParameter;

/** Locks the additive identity entry point and proves that the published integer path is untouched. */
final class SafeMatchedIdentityPublicApiTest extends TestCase
{
    public function testDomainExposesOnlyThreeFactoriesAndNoSqlSurface(): void
    {
        $domain = new ReflectionClass(Domain::class);
        self::assertTrue($domain->isFinal() && $domain->isReadOnly());
        $constructor = $domain->getConstructor();
        self::assertNotNull($constructor);
        self::assertTrue($constructor->isPrivate(), 'Only the factories create a domain.');

        $integer = $domain->getMethod('integer');
        self::assertTrue($integer->isPublic() && $integer->isStatic());
        self::assertContains((string) $integer->getReturnType(), ['self', Domain::class]);
        self::assertSame(['minimum' => 'mixed', 'maximum' => 'mixed'], self::parameters($integer));
        foreach (['text', 'binary'] as $name) {
            $factory = $domain->getMethod($name);
            self::assertTrue($factory->isPublic() && $factory->isStatic(), $name);
            self::assertContains((string) $factory->getReturnType(), ['self', Domain::class], $name);
            self::assertSame([], self::parameters($factory), $name);
        }

        $publicStatic = array_map(
            static fn(ReflectionMethod $method): string => $method->getName(),
            array_filter($domain->getMethods(ReflectionMethod::IS_PUBLIC), static fn(ReflectionMethod $method): bool => $method->isStatic() && !str_contains((string) $method->getDocComment(), '@internal')),
        );
        sort($publicStatic);
        self::assertSame(['binary', 'integer', 'text'], $publicStatic, 'Everything else on the domain is internal.');
    }

    public function testPlanSignaturePreservesNamedArguments(): void
    {
        $plan = new ReflectionClass(IdentityPlan::class);
        self::assertTrue($plan->isFinal() && $plan->isReadOnly());
        $constructor = $plan->getConstructor();
        self::assertNotNull($constructor);
        self::assertTrue($constructor->isPublic());
        self::assertSame([
            'schema' => 'string',
            'table' => 'string',
            'keyColumns' => 'array',
            'writableColumns' => 'array',
        ], self::parameters($constructor));
    }

    public function testRunByIdentitySignatureAndSensitiveParameters(): void
    {
        $attempt = new ReflectionClass(Attempt::class);
        self::assertTrue($attempt->isFinal());

        $method = $attempt->getMethod('runByIdentity');
        self::assertTrue($method->isPublic() && !$method->isStatic());
        self::assertSame('bool', (string) $method->getReturnType());
        self::assertSame([
            'pdo' => PDO::class,
            'plan' => IdentityPlan::class,
            'identity' => 'mixed',
            'assignments' => 'array',
            'ownership' => '?' . Ownership::class,
        ], self::parameters($method));
        $ownership = $method->getParameters()[4];
        self::assertTrue($ownership->isDefaultValueAvailable());
        self::assertNull($ownership->getDefaultValue(), 'Omitting the ownership selects it from the proven state.');
        foreach ([0, 2, 3] as $position) {
            self::assertCount(1, $method->getParameters()[$position]->getAttributes(SensitiveParameter::class), (string) $position);
        }

        self::assertSame('?' . Settlement::class, (string) $attempt->getMethod('settlement')->getReturnType());
        self::assertSame(['Owned', 'JoinHost'], array_column(Ownership::cases(), 'name'), 'No Auto case is added to the published enum.');
    }

    public function testThePublishedIntegerPathIsUnchanged(): void
    {
        $run = (new ReflectionClass(Attempt::class))->getMethod('run');
        self::assertSame([
            'pdo' => PDO::class,
            'plan' => LegacyPlan::class,
            'key' => 'int',
            'assignments' => 'array',
            'ownership' => Ownership::class,
        ], self::parameters($run));
        foreach ($run->getParameters() as $parameter) {
            self::assertFalse($parameter->isDefaultValueAvailable(), $parameter->getName() . ' stays required.');
        }

        $legacy = (new ReflectionClass(LegacyPlan::class))->getConstructor();
        self::assertNotNull($legacy);
        self::assertSame(['schema' => 'string', 'table' => 'string', 'keyColumn' => 'string', 'writableColumns' => 'array'], self::parameters($legacy));
    }

    /** @return array<string, string> */
    private static function parameters(ReflectionMethod $method): array
    {
        $actual = [];
        foreach ($method->getParameters() as $parameter) {
            $actual[$parameter->getName()] = (string) $parameter->getType();
        }

        return $actual;
    }
}
