<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Criteria;

use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use SensitiveParameter;

/**
 * A Host-reviewed target for a matched UPDATE of one InnoDB row.
 *
 * The Host warrants the permanent schema and table, a single-column primary or
 * non-null integer unique key, and transaction-safe effects that preserve the
 * key identity. The plan admits SET assignments only to registered columns;
 * eligible column values and the key's supported range are Host prerequisites.
 */
final readonly class SafeMatchedMutationPlan
{
    /** @var array<string, true> */
    private array $writableColumns;

    /**
     * @param string $schema Exact schema of the permanent InnoDB table.
     * @param string $table Exact table containing the unique integer target.
     * @param string $keyColumn Name of the single-column primary or unique non-null integer key.
     * @param array<array-key, mixed> $writableColumns Non-empty allowed SET names, unique ignoring case and excluding the key.
     *
     * @throws InvalidTransactionConfigurationException For invalid identifiers, an empty list, a duplicate or the key in the list.
     */
    public function __construct(
        /** @internal */
        public string $schema,
        /** @internal */
        public string $table,
        /** @internal */
        public string $keyColumn,
        array $writableColumns,
    ) {
        self::requireIdentifier($schema);
        self::requireIdentifier($table);
        self::requireIdentifier($keyColumn);

        if ($writableColumns === [] || !array_is_list($writableColumns)) {
            throw new InvalidTransactionConfigurationException('Register a non-empty list of writable columns.');
        }

        $names = [];
        $folded = [strtolower($keyColumn) => true];
        foreach ($writableColumns as $column) {
            if (!is_string($column)) {
                throw new InvalidTransactionConfigurationException('Writable columns must be identifier strings.');
            }
            self::requireIdentifier($column);
            $normalized = strtolower($column);
            if (isset($folded[$normalized])) {
                throw new InvalidTransactionConfigurationException('Writable columns cannot repeat or include the target key.');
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

    private static function requireIdentifier(string $identifier): void
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z_0-9]{0,63}\z/', $identifier) !== 1) {
            throw new InvalidTransactionConfigurationException('Use an ASCII SQL identifier of between 1 and 64 characters.');
        }
    }
}
