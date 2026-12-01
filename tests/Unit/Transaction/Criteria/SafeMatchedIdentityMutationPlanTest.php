<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Criteria;

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class SafeMatchedIdentityMutationPlanTest extends TestCase
{
    private static function composite(): Plan
    {
        return new Plan('app', 'rules', [
            'tenant_id' => Domain::integer(0, '18446744073709551615'),
            'code' => Domain::text(),
            'token' => Domain::binary(),
        ], ['is_active', 'effect']);
    }

    /** @return iterable<string, array{string, string, array<array-key, mixed>, array<array-key, mixed>}> */
    public static function invalidPlans(): iterable
    {
        $text = Domain::text();
        yield 'schema with dot' => ['two.schemas', 'rules', ['code' => $text], ['v']];
        yield 'table with whitespace' => ['app', "rules\n", ['code' => $text], ['v']];
        yield 'no identity column' => ['app', 'rules', [], ['v']];
        yield 'list instead of a map' => ['app', 'rules', [$text], ['v']];
        yield 'numeric key name' => ['app', 'rules', [7 => $text], ['v']];
        yield 'non domain value' => ['app', 'rules', ['code' => 'text'], ['v']];
        yield 'domain as class string' => ['app', 'rules', ['code' => Domain::class], ['v']];
        yield 'quoted identity column' => ['app', 'rules', ['`code`' => $text], ['v']];
        yield 'identity columns repeat ignoring case' => ['app', 'rules', ['Code' => $text, 'code' => $text], ['v']];
        yield 'no writable column' => ['app', 'rules', ['code' => $text], []];
        yield 'writable map instead of a list' => ['app', 'rules', ['code' => $text], ['a' => 'v']];
        yield 'non string writable column' => ['app', 'rules', ['code' => $text], [5]];
        yield 'writable columns repeat ignoring case' => ['app', 'rules', ['code' => $text], ['V', 'v']];
        yield 'identity column is writable' => ['app', 'rules', ['code' => $text], ['v', 'CODE']];
    }

    /**
     * @param array<array-key, mixed> $keys
     * @param array<array-key, mixed> $writable
     */
    #[DataProvider('invalidPlans')]
    public function testPlanRejectsInvalidShapes(string $schema, string $table, array $keys, array $writable): void
    {
        $this->expectException(InvalidTransactionConfigurationException::class);

        new Plan($schema, $table, $keys, $writable);
    }

    public function testCompositeIdentityIsNormalizedToPlanOrderFromAnyInputOrder(): void
    {
        $values = self::composite()->normalizeIdentity(['token' => "\0\xff", 'tenant_id' => 42, 'code' => 'ABC-001']);

        self::assertSame(['42', 'ABC-001', "\0\xff"], $values);
    }

    public function testScalarIdentityForASingleColumnPlan(): void
    {
        $plan = new Plan('app', 'products', ['code' => Domain::text()], ['v']);

        self::assertSame(['ABC-001'], $plan->normalizeIdentity('ABC-001'));
        self::assertSame(['1e3'], $plan->normalizeIdentity('1e3'), 'A numeric-looking text value is text.');
        self::assertSame([''], $plan->normalizeIdentity(''), 'An empty text value is a value.');
        self::assertSame(['ABC-001'], $plan->normalizeIdentity(['code' => 'ABC-001']), 'The exact map is also valid for one column.');
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidIdentities(): iterable
    {
        yield 'scalar for several columns' => ['ABC'];
        yield 'empty map' => [[]];
        yield 'missing column' => [['tenant_id' => 1, 'code' => 'a']];
        yield 'extra column' => [['tenant_id' => 1, 'code' => 'a', 'token' => 'b', 'other' => 1]];
        yield 'list instead of map' => [[1, 'a', 'b']];
        yield 'wrong case in a name' => [['Tenant_id' => 1, 'code' => 'a', 'token' => 'b']];
        yield 'integer given as float' => [['tenant_id' => 1.0, 'code' => 'a', 'token' => 'b']];
        yield 'integer given as non canonical text' => [['tenant_id' => '01', 'code' => 'a', 'token' => 'b']];
        yield 'integer given as exponent text' => [['tenant_id' => '1e3', 'code' => 'a', 'token' => 'b']];
        yield 'integer above its declared range' => [['tenant_id' => '18446744073709551616', 'code' => 'a', 'token' => 'b']];
        yield 'integer below its declared range' => [['tenant_id' => -1, 'code' => 'a', 'token' => 'b']];
        yield 'text given as int' => [['tenant_id' => 1, 'code' => 5, 'token' => 'b']];
        yield 'text given as bool' => [['tenant_id' => 1, 'code' => true, 'token' => 'b']];
        yield 'binary given as null' => [['tenant_id' => 1, 'code' => 'a', 'token' => null]];
        yield 'binary given as object' => [['tenant_id' => 1, 'code' => 'a', 'token' => new stdClass()]];
    }

    #[DataProvider('invalidIdentities')]
    public function testInvalidIdentityIsRefusedBeforeAnyIo(mixed $identity): void
    {
        $this->expectException(InvalidTransactionConfigurationException::class);

        self::composite()->normalizeIdentity($identity);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidScalars(): iterable
    {
        yield 'null' => [null];
        yield 'bool' => [true];
        yield 'float' => [1.5];
        yield 'object' => [new stdClass()];
    }

    #[DataProvider('invalidScalars')]
    public function testWeakScalarBoundaryRefusesWhatItCouldCoerce(mixed $identity): void
    {
        $plan = new Plan('app', 'products', ['id' => Domain::integer(1, 100)], ['v']);

        $this->expectException(InvalidTransactionConfigurationException::class);

        $plan->normalizeIdentity($identity);
    }

    public function testIntegerRangeIsEnforcedExactly(): void
    {
        $plan = new Plan('app', 'products', ['id' => Domain::integer(-5, 5)], ['v']);

        self::assertSame(['-5'], $plan->normalizeIdentity(-5));
        self::assertSame(['5'], $plan->normalizeIdentity('5'));
        foreach ([-6, 6, '6', '-6'] as $outside) {
            try {
                $plan->normalizeIdentity($outside);
                self::fail('A value outside the declared range must be refused.');
            } catch (InvalidTransactionConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testAssignmentsFollowTheSameContractAsTheLegacyPlan(): void
    {
        $plan = self::composite();

        self::assertSame(['effect' => 'deny'], $plan->validateAssignments(['effect' => 'deny']));
        foreach ([[], ['unknown' => 1], ['EFFECT' => 'x'], ['code' => 'x'], ['effect' => 1.5], ['effect' => ['x']], [1 => 'x']] as $invalid) {
            try {
                $plan->validateAssignments($invalid);
                self::fail('Invalid assignments must be refused.');
            } catch (InvalidTransactionConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
