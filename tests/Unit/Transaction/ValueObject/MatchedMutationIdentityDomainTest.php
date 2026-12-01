<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\ValueObject;

use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class MatchedMutationIdentityDomainTest extends TestCase
{
    /** @return iterable<string, array{mixed, ?string}> */
    public static function canonicalValues(): iterable
    {
        yield 'zero' => [0, '0'];
        yield 'zero text' => ['0', '0'];
        yield 'negative int' => [-7, '-7'];
        yield 'PHP int maximum' => [PHP_INT_MAX, '9223372036854775807'];
        yield 'PHP int minimum' => [PHP_INT_MIN, '-9223372036854775808'];
        yield 'one above the PHP int maximum' => ['9223372036854775808', '9223372036854775808'];
        yield 'unsigned maximum' => ['18446744073709551615', '18446744073709551615'];
        yield 'two to the 53 plus one' => ['9007199254740993', '9007199254740993'];
        yield 'one above the unsigned maximum' => ['18446744073709551616', null];
        yield 'one below the signed minimum' => ['-9223372036854775809', null];
        yield 'negative zero' => ['-0', null];
        yield 'leading zero' => ['01', null];
        yield 'plus sign' => ['+1', null];
        yield 'whitespace' => [' 1', null];
        yield 'trailing newline' => ["1\n", null];
        yield 'exponent' => ['1e3', null];
        yield 'fraction' => ['1.0', null];
        yield 'empty' => ['', null];
        yield 'float' => [1.0, null];
        yield 'bool' => [true, null];
        yield 'null' => [null, null];
        yield 'array' => [[1], null];
    }

    #[DataProvider('canonicalValues')]
    public function testCanonicalIntegerIsExactAndStrict(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, Domain::canonicalInteger($value));
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function comparisons(): iterable
    {
        yield 'equal' => ['5', '5', 0];
        yield 'shorter is smaller' => ['9', '10', -1];
        yield 'longer is larger' => ['100', '99', 1];
        yield 'same length by digit' => ['9007199254740992', '9007199254740993', -1];
        yield 'negative below positive' => ['-1', '1', -1];
        yield 'positive above negative' => ['1', '-1', 1];
        yield 'both negative, larger magnitude is smaller' => ['-10', '-9', -1];
        yield 'both negative, smaller magnitude is larger' => ['-9', '-10', 1];
        yield 'beyond the PHP int range' => ['18446744073709551615', '18446744073709551614', 1];
    }

    #[DataProvider('comparisons')]
    public function testComparisonIsExactWithoutFloats(string $left, string $right, int $expected): void
    {
        self::assertSame($expected, Domain::compare($left, $right));
    }

    public function testFactoriesBuildTheThreeDomains(): void
    {
        $integer = Domain::integer(-5, '18446744073709551615');
        self::assertSame(Domain::INTEGER, $integer->kind);
        self::assertSame('-5', $integer->minimum);
        self::assertSame('18446744073709551615', $integer->maximum);
        self::assertSame(Domain::TEXT, Domain::text()->kind);
        self::assertNull(Domain::text()->minimum);
        self::assertSame(Domain::BINARY, Domain::binary()->kind);
        self::assertSame('7', Domain::integer(7, 7)->minimum, 'A single-value range is valid.');
    }

    /** @return iterable<string, array{mixed, mixed}> */
    public static function invalidRanges(): iterable
    {
        yield 'minimum above maximum' => [5, 4];
        yield 'float bound' => [0, 1.5];
        yield 'bool bound' => [false, 1];
        yield 'null bound' => [null, 1];
        yield 'non canonical text' => ['01', 5];
        yield 'below the BIGINT envelope' => ['-9223372036854775809', 0];
        yield 'above the BIGINT envelope' => [0, '18446744073709551616'];
    }

    #[DataProvider('invalidRanges')]
    public function testInvalidIntegerRangeIsRefused(mixed $minimum, mixed $maximum): void
    {
        $this->expectException(InvalidTransactionConfigurationException::class);

        // The runtime signature is mixed so that a weak caller cannot slip a float or bool through; call it as one would.
        (new ReflectionMethod(Domain::class, 'integer'))->invoke(null, $minimum, $maximum);
    }
}
