<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Repository;

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use SensitiveParameter;

/**
 * The normalized target of one matched mutation: the table, the complete identity predicate and its values.
 *
 * One target builds the predicate used by both the locking read and the UPDATE, so
 * they can never address different rows, and it verifies the locked row against the
 * identity's domain. The legacy positive integer path keeps its exact SQL and proof.
 *
 * @internal
 */
final readonly class MatchedMutationTarget
{
    /**
     * @param list<array{name: string, kind: string, value: string}> $columns Identity columns in key order with canonical values.
     */
    private function __construct(
        public string $schema,
        public string $table,
        #[SensitiveParameter]
        private array $columns,
        private ?int $legacyKey,
        private bool $outsideDeclaredRange = false,
    ) {}

    /** Whether this is the published single positive integer identity, whose admission and SQL stay unchanged. */
    public function isLegacy(): bool
    {
        return $this->legacyKey !== null;
    }

    /** The published single positive integer identity, with its original SQL and proof. */
    public static function legacy(SafeMatchedMutationPlan $plan, int $key): self
    {
        return new self($plan->schema, $plan->table, [['name' => $plan->keyColumn, 'kind' => Domain::INTEGER, 'value' => (string) $key]], $key);
    }

    /**
     * @param non-empty-list<string> $values Normalized by the plan, one per identity column in plan order.
     */
    public static function identity(SafeMatchedIdentityMutationPlan $plan, #[SensitiveParameter] array $values): self
    {
        $columns = [];
        $index = 0;
        foreach ($plan->keyColumns as $name => $domain) {
            $columns[] = ['name' => $name, 'kind' => $domain->kind, 'value' => $values[$index]];
            ++$index;
        }

        return new self($plan->schema, $plan->table, $columns, null);
    }

    /**
     * The one integer identity of an integer lookup whose canonical value lies outside the plan's declared range.
     *
     * The predicate and the lossless typed binding are exactly those of {@see self::identity()} for the same value, so
     * the actual locking read is sent unchanged. Only its proof differs: any row that read returns, even one carrying
     * the exact canonical value, is an observed contradiction of the Host-declared domain and is refused before any
     * UPDATE. This certifies no schema. An empty read stays the ordinary absence, under the existing proofs.
     *
     * @param string $value Canonical base-10 integer inside the BIGINT envelope and outside the declared range, as
     *                      {@see SafeMatchedIdentityMutationPlan::normalizeIntegerLookup()} computed it.
     */
    public static function outsideDeclaredRange(SafeMatchedIdentityMutationPlan $plan, #[SensitiveParameter] string $value): self
    {
        $target = self::identity($plan, [$value]);

        return new self($target->schema, $target->table, $target->columns, null, true);
    }

    /** The key columns selected by the locking read. */
    public function selectList(): string
    {
        return implode(', ', array_map(static fn(array $column): string => sprintf('`%s`', $column['name']), $this->columns));
    }

    /** The one complete predicate, used unchanged by the locking read and the UPDATE. */
    public function predicate(): string
    {
        if ($this->legacyKey !== null) {
            return sprintf('`%s` = :key', $this->columns[0]['name']);
        }

        $parts = [];
        foreach ($this->columns as $index => $column) {
            $parts[] = sprintf($column['kind'] === Domain::BINARY ? '`%s` = UNHEX(:k%d)' : '`%s` = :k%d', $column['name'], $index);
        }

        return implode(' AND ', $parts);
    }

    /**
     * Typed values by placeholder. Integers inside the PHP range bind as ints, every other integer as its exact
     * decimal text, binary identities as hexadecimal text so no byte depends on the connection character set.
     *
     * @return array<string, int|string>
     */
    public function bindings(): array
    {
        if ($this->legacyKey !== null) {
            return [':key' => $this->legacyKey];
        }

        $bindings = [];
        foreach ($this->columns as $index => $column) {
            $bindings[':k' . $index] = match ($column['kind']) {
                Domain::INTEGER => (string) (int) $column['value'] === $column['value'] ? (int) $column['value'] : $column['value'],
                Domain::BINARY => bin2hex($column['value']),
                default => $column['value'],
            };
        }

        return $bindings;
    }

    /**
     * Proves what the locked read can show about the exact identity in the declared domain. It does not certify the
     * schema: a text domain over a numeric column is only detectable when the driver returns the number as a number.
     *
     * @param list<mixed> $row
     * @param bool $emptyBecomesNull The Host's PDO::NULL_EMPTY_STRING is in effect, so the driver returns a zero-length
     *                               string as null. Identity columns are NOT NULL by the Host's reviewed schema, hence
     *                               such a null is the empty string and only that: it is restored for a text
     *                               component, and for a binary one only when empty bytes were requested.
     *
     * @throws MatchedMutationExecutionException When the row does not identify the exact target.
     */
    public function verifyRow(#[SensitiveParameter] array $row, bool $emptyBecomesNull = false): void
    {
        if ($this->legacyKey !== null) {
            if (count($row) !== 1 || ($row[0] !== $this->legacyKey && $row[0] !== (string) $this->legacyKey)) {
                throw new MatchedMutationExecutionException('The locked row does not identify the exact target.', Stage::Read);
            }

            return;
        }

        if ($this->outsideDeclaredRange) {
            // The declaration says no row can exist outside its domain: a returned one is an observed contradiction,
            // whatever value it carries, and is never accepted as the target. No schema is certified either way.
            throw new MatchedMutationExecutionException('The locked read returned a row for a value outside the declared identity range.', Stage::Read);
        }
        if (count($row) !== count($this->columns)) {
            throw new MatchedMutationExecutionException('The locked row does not identify the exact target.', Stage::Read);
        }
        foreach ($this->columns as $index => $column) {
            $returned = $row[$index];
            $matches = match ($column['kind']) {
                Domain::INTEGER => Domain::canonicalInteger($returned) === $column['value'],
                Domain::BINARY => $returned === $column['value'] || ($emptyBecomesNull && $returned === null && $column['value'] === ''),
                // Text identity is the column's own equality; the locked row only has to be a string, not a coerced number.
                default => is_string($returned) || ($emptyBecomesNull && $returned === null),
            };
            if (!$matches) {
                throw new MatchedMutationExecutionException('The locked row does not identify the exact target.', Stage::Read);
            }
        }
    }
}
