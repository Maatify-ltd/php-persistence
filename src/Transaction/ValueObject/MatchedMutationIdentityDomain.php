<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\ValueObject;

use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use SensitiveParameter;

/**
 * The value and equality domain of one identity column of a matched mutation.
 *
 * The Host declares the domain that its reviewed schema actually has. It is a
 * value requirement, never SQL: the library binds and compares only values of
 * that domain, and refuses anything else before any connection access.
 *
 * - integer: an exact SQL integer of a closed range, from signed BIGINT minimum
 *   to unsigned BIGINT maximum.
 * - text: a string compared by the column's own equality, collation and
 *   encoding. The Host guarantees that the value is representable in the
 *   connection and column encoding.
 * - binary: a string of bytes compared byte for byte.
 */
final readonly class MatchedMutationIdentityDomain
{
    /** @internal */
    public const INTEGER = 'integer';

    /** @internal */
    public const TEXT = 'text';

    /** @internal */
    public const BINARY = 'binary';

    /** @internal */
    public const SMALLEST_INTEGER = '-9223372036854775808';

    /** @internal */
    public const LARGEST_INTEGER = '18446744073709551615';

    private function __construct(
        /** @internal */
        public string $kind,
        /** @internal */
        public ?string $minimum,
        /** @internal */
        public ?string $maximum,
    ) {}

    /**
     * An exact integer identity within a closed range.
     *
     * @param int|string $minimum Inclusive lower bound as an int or a canonical base-10 string, not below -9223372036854775808.
     * @param int|string $maximum Inclusive upper bound as an int or a canonical base-10 string, not above 18446744073709551615.
     *
     * @throws InvalidTransactionConfigurationException For a bound that is not a canonical integer, a range outside the BIGINT envelope or a minimum above the maximum.
     */
    public static function integer(mixed $minimum, mixed $maximum): self
    {
        $lowest = self::canonicalBound($minimum);
        $highest = self::canonicalBound($maximum);
        if (self::compare($lowest, $highest) > 0) {
            throw new InvalidTransactionConfigurationException('The integer identity range must not be empty.');
        }

        return new self(self::INTEGER, $lowest, $highest);
    }

    /** A text identity compared by the column's equality, collation and encoding. */
    public static function text(): self
    {
        return new self(self::TEXT, null, null);
    }

    /** A binary identity compared byte for byte. */
    public static function binary(): self
    {
        return new self(self::BINARY, null, null);
    }

    /**
     * Returns the canonical base-10 text of an int or a canonical integer string, or null for anything else.
     *
     * @internal
     */
    public static function canonicalInteger(#[SensitiveParameter] mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (!is_string($value) || preg_match('/\A(?:0|-?[1-9][0-9]{0,19})\z/', $value) !== 1) {
            return null;
        }

        return self::compare($value, self::SMALLEST_INTEGER) >= 0 && self::compare($value, self::LARGEST_INTEGER) <= 0 ? $value : null;
    }

    /**
     * Compares two canonical integer strings exactly, without floats.
     *
     * @internal
     */
    public static function compare(#[SensitiveParameter] string $left, #[SensitiveParameter] string $right): int
    {
        $leftNegative = $left[0] === '-';
        $rightNegative = $right[0] === '-';
        if ($leftNegative !== $rightNegative) {
            return $leftNegative ? -1 : 1;
        }
        $leftDigits = $leftNegative ? substr($left, 1) : $left;
        $rightDigits = $rightNegative ? substr($right, 1) : $right;
        $order = strlen($leftDigits) <=> strlen($rightDigits) ?: strcmp($leftDigits, $rightDigits) <=> 0;

        return $leftNegative ? -$order : $order;
    }

    private static function canonicalBound(mixed $bound): string
    {
        $canonical = self::canonicalInteger($bound);
        if ($canonical === null) {
            throw new InvalidTransactionConfigurationException('An integer identity bound must be an int or a canonical base-10 integer string within the BIGINT range.');
        }

        return $canonical;
    }
}
