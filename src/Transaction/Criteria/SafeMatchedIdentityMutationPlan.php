<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Criteria;

use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain;
use SensitiveParameter;

/**
 * A Host-reviewed target for a matched UPDATE of one InnoDB row, identified by a complete unique key.
 *
 * The Host warrants the permanent schema and table, a complete PRIMARY or UNIQUE
 * key over exactly the declared NOT NULL columns, the value domain of each
 * column and transaction-safe effects that preserve the identity. The plan
 * admits SET assignments only to registered columns. Column values are Host
 * prerequisites. The plan is reusable: register it once, then pass only the
 * identity and the changed values.
 */
final readonly class SafeMatchedIdentityMutationPlan
{
    /**
     * @var non-empty-array<string, MatchedMutationIdentityDomain>
     * @internal
     */
    public array $keyColumns;

    /** @var array<string, true> */
    private array $writableColumns;

    /**
     * @param string $schema Exact schema of the permanent InnoDB table.
     * @param string $table Exact table containing the unique identity.
     * @param array<array-key, mixed> $keyColumns Non-empty exact column name => MatchedMutationIdentityDomain, in key order.
     * @param array<array-key, mixed> $writableColumns Non-empty list of allowed SET names, unique ignoring case and excluding every key column.
     *
     * @throws InvalidTransactionConfigurationException For invalid identifiers, a non-domain value, an empty list, a duplicate or a key column in the list.
     */
    public function __construct(
        /** @internal */
        public string $schema,
        /** @internal */
        public string $table,
        array $keyColumns,
        array $writableColumns,
    ) {
        self::requireIdentifier($schema);
        self::requireIdentifier($table);

        if ($keyColumns === []) {
            throw new InvalidTransactionConfigurationException('Register at least one identity column.');
        }
        $folded = [];
        $domains = [];
        foreach ($keyColumns as $column => $domain) {
            if (!is_string($column) || !$domain instanceof MatchedMutationIdentityDomain) {
                throw new InvalidTransactionConfigurationException('Register identity columns as exact column name => MatchedMutationIdentityDomain.');
            }
            self::requireIdentifier($column);
            $normalized = strtolower($column);
            if (isset($folded[$normalized])) {
                throw new InvalidTransactionConfigurationException('Identity columns cannot repeat ignoring case.');
            }
            $folded[$normalized] = true;
            $domains[$column] = $domain;
        }
        $this->keyColumns = $domains;

        if ($writableColumns === [] || !array_is_list($writableColumns)) {
            throw new InvalidTransactionConfigurationException('Register a non-empty list of writable columns.');
        }

        $names = [];
        foreach ($writableColumns as $column) {
            if (!is_string($column)) {
                throw new InvalidTransactionConfigurationException('Writable columns must be identifier strings.');
            }
            self::requireIdentifier($column);
            $normalized = strtolower($column);
            if (isset($folded[$normalized])) {
                throw new InvalidTransactionConfigurationException('Writable columns cannot repeat or include an identity column.');
            }

            $names[$column] = true;
            $folded[$normalized] = true;
        }

        $this->writableColumns = $names;
    }

    /**
     * Checks the entire payload before any connection access and narrows its types.
     *
     * @param array<array-key, mixed> $assignments
     * @return non-empty-array<string, int|string|bool|null>
     *
     * @throws InvalidTransactionConfigurationException For empty assignments, unknown columns or unsupported value types.
     *
     * @internal
     */
    public function validateAssignments(#[SensitiveParameter] array $assignments): array
    {
        if ($assignments === []) {
            throw new InvalidTransactionConfigurationException('Supply at least one registered SET assignment.');
        }

        foreach ($assignments as $column => $value) {
            if (!is_string($column) || !isset($this->writableColumns[$column])) {
                throw new InvalidTransactionConfigurationException('SET assignments must use exact registered column names.');
            }
            if (is_int($value) || is_string($value) || is_bool($value) || $value === null) {
                continue;
            }

            throw new InvalidTransactionConfigurationException('SET values must be integers, strings, booleans or null.');
        }

        return $assignments;
    }

    /**
     * Normalizes an identity to the plan's column order and domains, before any connection access.
     *
     * @return non-empty-list<string> One canonical value per identity column, in plan order; integers as canonical base-10 text.
     *
     * @throws InvalidTransactionConfigurationException For a missing, extra, duplicated or mistyped identity value, or a scalar for several columns.
     *
     * @internal
     */
    public function normalizeIdentity(#[SensitiveParameter] mixed $identity): array
    {
        if (is_array($identity)) {
            if ($identity === [] || count($identity) !== count($this->keyColumns)) {
                throw new InvalidTransactionConfigurationException('Supply exactly one value for each registered identity column.');
            }
            $ordered = [];
            foreach ($this->keyColumns as $column => $domain) {
                if (!array_key_exists($column, $identity)) {
                    throw new InvalidTransactionConfigurationException('The identity must use the exact registered column names.');
                }
                $ordered[] = self::normalizeValue($domain, $identity[$column]);
            }

            return $ordered;
        }

        if (count($this->keyColumns) !== 1) {
            throw new InvalidTransactionConfigurationException('A scalar identity is only valid for a plan with one identity column.');
        }
        foreach ($this->keyColumns as $domain) {
            return [self::normalizeValue($domain, $identity)];
        }

    }

    /**
     * Normalizes the identity of an integer lookup, before any connection access. Only a plan with exactly one
     * integer identity column qualifies. The value must be a canonical integer (an int, or a base-10 string with an
     * optional minus on a nonzero value and no plus, leading zeros, exponent or whitespace) inside the BIGINT envelope,
     * given as a scalar or as the exact one-column map; unlike {@see self::normalizeIdentity()} it is not refused for lying
     * outside the declared range. Instead the returned flag says whether it does, computed from the plan's own
     * declared domain, so a caller can never choose it.
     *
     * @return array{string, bool} The canonical base-10 value, and whether it lies outside the declared range.
     *
     * @throws InvalidTransactionConfigurationException For a plan that is not one integer column, a missing, extra or misnamed map entry, or a value that is not a canonical integer inside the envelope.
     *
     * @internal
     */
    public function normalizeIntegerLookup(#[SensitiveParameter] mixed $identity): array
    {
        $column = array_key_first($this->keyColumns);
        $domain = count($this->keyColumns) === 1 ? $this->keyColumns[$column] : null;
        if ($domain === null || $domain->kind !== MatchedMutationIdentityDomain::INTEGER || $domain->minimum === null || $domain->maximum === null) {
            throw new InvalidTransactionConfigurationException('An integer lookup requires a plan with exactly one integer identity column.');
        }

        if (is_array($identity)) {
            if (count($identity) !== 1) {
                throw new InvalidTransactionConfigurationException('Supply exactly one value for each registered identity column.');
            }
            if (!array_key_exists($column, $identity)) {
                throw new InvalidTransactionConfigurationException('The identity must use the exact registered column names.');
            }
            $identity = $identity[$column];
        }

        $canonical = MatchedMutationIdentityDomain::canonicalInteger($identity);
        if ($canonical === null) {
            throw new InvalidTransactionConfigurationException('An integer lookup value must be an exact canonical integer inside the BIGINT envelope.');
        }

        return [
            $canonical,
            MatchedMutationIdentityDomain::compare($canonical, $domain->minimum) < 0 || MatchedMutationIdentityDomain::compare($canonical, $domain->maximum) > 0,
        ];
    }

    private static function normalizeValue(MatchedMutationIdentityDomain $domain, #[SensitiveParameter] mixed $value): string
    {
        if ($domain->kind === MatchedMutationIdentityDomain::INTEGER) {
            $canonical = MatchedMutationIdentityDomain::canonicalInteger($value);
            if ($canonical === null
                || $domain->minimum === null
                || $domain->maximum === null
                || MatchedMutationIdentityDomain::compare($canonical, $domain->minimum) < 0
                || MatchedMutationIdentityDomain::compare($canonical, $domain->maximum) > 0
            ) {
                throw new InvalidTransactionConfigurationException('An integer identity value must be an exact integer inside its declared range.');
            }

            return $canonical;
        }

        if (!is_string($value)) {
            throw new InvalidTransactionConfigurationException('A text or binary identity value must be a string.');
        }

        return $value;
    }

    private static function requireIdentifier(string $identifier): void
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z_0-9]{0,63}\z/', $identifier) !== 1) {
            throw new InvalidTransactionConfigurationException('Use an ASCII SQL identifier of between 1 and 64 characters.');
        }
    }
}
