<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Transaction;

use Maatify\PhpPersistence\Tests\Integration\IntegrationTestCase;
use Maatify\PhpPersistence\Tests\Integration\Support\PartnerProcess;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum as Stage;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationTransactionOutcomeEnum as Transaction;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;
use Maatify\PhpPersistence\Transaction\Repository\TransactionConnectionClaim;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

/**
 * Real MySQL and MariaDB evidence for the identity-based matched mutation: exact binding and equality per domain,
 * the single locked target, the four driver modes, automatic ownership and the real concurrent windows.
 */
final class PdoSafeMatchedIdentityMutationIntegrationTest extends IntegrationTestCase
{
    private const SESSION_PROBE = 'SELECT @@SESSION.autocommit, @@SESSION.sql_mode, @@SESSION.completion_type, @@SESSION.foreign_key_checks, @@SESSION.unique_checks, @@SESSION.innodb_lock_wait_timeout';

    private PDO $observer;

    private string $schema;

    /** @var list<string> */
    private array $fixtures = [];

    protected function setUp(): void
    {
        $this->observer = $this->connect();
        $this->schema = self::setting('DATABASE');
    }

    protected function tearDown(): void
    {
        foreach ($this->fixtures as $table) {
            $this->observer->exec("DROP TABLE IF EXISTS `$table`");
        }
        $this->fixtures = [];
        parent::tearDown();
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function driverModes(): iterable
    {
        yield 'native prepares, buffered' => [false, true];
        yield 'native prepares, unbuffered' => [false, false];
        yield 'emulated prepares, buffered' => [true, true];
        yield 'emulated prepares, unbuffered' => [true, false];
    }

    /** @return iterable<string, array{bool, bool, bool, string}> */
    public static function modesByOwnership(): iterable
    {
        foreach (self::driverModes() as $mode => [$emulated, $buffered]) {
            foreach (['automatic idle' => 'auto-idle', 'automatic active' => 'auto-active', 'explicit Owned' => 'owned', 'explicit JoinHost' => 'join'] as $label => $path) {
                yield "$mode / $label" => [$emulated, $buffered, false, $path];
                yield "$mode / $label / FOUND_ROWS" => [$emulated, $buffered, true, $path];
            }
        }
    }

    /**
     * The matched, unchanged and missing outcomes of one Eligibility-shaped four-column binary identity are
     * distinguished by the locked read, never by the affected-row count, under every driver mode and FOUND_ROWS
     * setting and on every ownership path. The Host's connection settings are the same afterwards.
     */
    #[DataProvider('modesByOwnership')]
    public function testMatchedUnchangedAndMissingOutcomesInEveryModeAndOwnershipPath(bool $emulated, bool $buffered, bool $foundRows, string $path): void
    {
        $table = $this->rules();
        $this->insertRule($table, ['user', '42', 'country', 'EG'], 'allow');
        $pdo = $this->eligible($emulated, $buffered, foundRows: $foundRows);
        $before = $this->sessionSettings($pdo);
        $joined = $path === 'join' || $path === 'auto-active';
        $ownership = match ($path) {
            'owned' => Ownership::Owned,
            'join' => Ownership::JoinHost,
            default => null,
        };
        $plan = $this->rulesPlan($table);
        if ($joined) {
            self::assertTrue($pdo->beginTransaction());
        }

        $changed = new Attempt();
        self::assertTrue($changed->runByIdentity($pdo, $plan, ['dv' => 'EG', 'st' => 'user', 'dk' => 'country', 'sid' => '42'], ['effect' => 'deny'], $ownership));
        self::assertSame($this->successReceipt($joined), $this->receipt($changed));
        self::assertSame($joined ? 'allow' : 'deny', $this->effectOf($table, 'EG'), $joined ? 'Pending in the Host transaction, not visible to others.' : 'Committed.');

        $unchanged = new Attempt();
        self::assertTrue($unchanged->runByIdentity($pdo, $plan, ['st' => 'user', 'sid' => '42', 'dk' => 'country', 'dv' => 'EG'], ['effect' => 'deny'], $ownership), 'An unchanged row is matched with either FOUND_ROWS setting.');
        self::assertSame($this->successReceipt($joined), $this->receipt($unchanged));

        $missing = new Attempt();
        self::assertFalse($missing->runByIdentity($pdo, $plan, ['st' => 'user', 'sid' => '42', 'dk' => 'country', 'dv' => 'XX'], ['effect' => 'deny'], $ownership));
        self::assertSame([
            'operationOutcome' => 'NO_MATCH',
            'transactionOutcome' => $joined ? 'HOST_ACTIVE' : 'ROLLED_BACK',
            'disposition' => $joined ? 'HOST_ACTIVE_CONFIRMED' : 'IDLE_CONFIRMED',
            'failureStage' => null,
            'sqlState' => null,
            'driverCode' => null,
        ], $this->receipt($missing));
        self::assertSame(1, $this->rowCount($table), 'A missing identity inserts nothing.');

        if ($joined) {
            self::assertTrue($pdo->commit());
        }
        self::assertSame('deny', $this->effectOf($table, 'EG'));
        self::assertSame($before, $this->sessionSettings($pdo), 'No session setting changed.');
        self::assertSame($emulated, (bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));
        self::assertSame($buffered, (bool) $pdo->getAttribute(Mysql::ATTR_USE_BUFFERED_QUERY));
    }

    /** @return iterable<string, array{bool, bool, string}> */
    public static function integerBoundaries(): iterable
    {
        foreach (self::driverModes() as $mode => [$emulated, $buffered]) {
            foreach (['signed' => ['sg', '-9223372036854775808', '9223372036854775807'], 'unsigned' => ['un', '0', '18446744073709551615']] as $kind => $definition) {
                yield "$mode / $kind" => [$emulated, $buffered, $kind];
            }
        }
    }

    /**
     * An exact integer identity touches only its own row, including the values that a float or a narrower
     * integer would conflate: the neighbours on both sides of two to the 53, of PHP_INT_MAX and of each BIGINT
     * limit. The change counter proves after every call that the requested value, and only it, was written.
     */
    #[DataProvider('integerBoundaries')]
    public function testExactIntegerIdentityNeverTouchesANeighbouringValue(bool $emulated, bool $buffered, string $kind): void
    {
        $signed = $kind === 'signed';
        $values = $signed
            ? ['-9223372036854775808', '-9223372036854775807', '-9007199254740993', '-9007199254740992', '-9007199254740991', '-1', '0', '1', '9007199254740991', '9007199254740992', '9007199254740993', '9223372036854775806', '9223372036854775807']
            : ['0', '1', '9007199254740991', '9007199254740992', '9007199254740993', '9223372036854775806', '9223372036854775807', '9223372036854775808', '9223372036854775809', '18446744073709551614', '18446744073709551615'];
        $table = $this->fixture('ints', 'id ' . ($signed ? 'BIGINT' : 'BIGINT UNSIGNED') . ' NOT NULL PRIMARY KEY, v INT NOT NULL');
        foreach ($values as $value) {
            $this->observer->exec("INSERT INTO `$table` (id, v) VALUES ($value, 0)");
        }
        $minimum = $signed ? '-9223372036854775808' : 0;
        $maximum = $signed ? '9223372036854775807' : '18446744073709551615';
        $plan = new Plan($this->schema, $table, ['id' => Domain::integer($minimum, $maximum)], ['v']);
        $pdo = $this->eligible($emulated, $buffered);

        foreach ($values as $index => $value) {
            $given = (string) (int) $value === $value ? (int) $value : $value;
            $attempt = new Attempt();
            // Alternate the scalar and the one-column map: both must address exactly the same row.
            self::assertTrue($attempt->runByIdentity($pdo, $plan, $index % 2 === 0 ? $given : ['id' => $given], ['v' => $index + 1]), $value);
            self::assertSame(
                array_map(static fn(int $position): int => $position <= $index ? $position + 1 : 0, array_keys($values)),
                $this->column($table, 'v', 'id'),
                "Only $value changed.",
            );
        }
        $untouched = new Attempt();
        self::assertFalse($untouched->runByIdentity($pdo, $plan, $signed ? '9223372036854775805' : '18446744073709551613', ['v' => 99]));
        self::assertNotContains(99, $this->column($table, 'v', 'id'));
    }

    /**
     * Text identity follows the column's own equality and collation, never a PHP comparison or a numeric
     * conversion: a case-sensitive column keeps 'a' and 'A' apart, a case-insensitive one keeps them as one
     * identity, and numeric-looking text is text.
     */
    #[DataProvider('driverModes')]
    public function testTextIdentityFollowsTheColumnEqualityAndNeverBecomesANumber(bool $emulated, bool $buffered): void
    {
        $exact = $this->fixture('text_bin', 'code VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL PRIMARY KEY, v INT NOT NULL');
        $folded = $this->fixture('text_ci', 'code VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL PRIMARY KEY, v INT NOT NULL');
        $codes = ['abc-001', 'ABC-001', '1000', '1e3', '01', '1', '', 'مرحبا', "emoji \u{1F600}", "it's \"quoted\" \\ done"];
        foreach ([$exact, $folded] as $table) {
            foreach ($codes as $code) {
                if ($table === $folded && in_array($code, ['ABC-001'], true)) {
                    continue; // The same identity as 'abc-001' in this column.
                }
                $statement = $this->observer->prepare("INSERT INTO `$table` (code, v) VALUES (?, 0)");
                $statement->execute([$code]);
            }
        }
        $pdo = $this->eligible($emulated, $buffered);
        $exactPlan = new Plan($this->schema, $exact, ['code' => Domain::text()], ['v']);
        $foldedPlan = new Plan($this->schema, $folded, ['code' => Domain::text()], ['v']);

        foreach ($codes as $position => $code) {
            $attempt = new Attempt();
            self::assertTrue($attempt->runByIdentity($pdo, $exactPlan, $code, ['v' => 7]), $code);
            $changed = array_map(strval(...), array_keys(array_filter($this->map($exact, 'code', 'v'), static fn(int $value): bool => $value === 7)));
            self::assertSame([$code], $changed, "Only '$code' changed in the case-sensitive column.");
            $this->observer->exec("UPDATE `$exact` SET v = 0");
        }
        $this->observer->exec("UPDATE `$folded` SET v = 0");
        self::assertTrue((new Attempt())->runByIdentity($pdo, $foldedPlan, 'ABC-001', ['v' => 7]));
        self::assertSame(7, $this->map($folded, 'code', 'v')['abc-001'], "The case-insensitive column's own equality decides the identity.");
        self::assertFalse((new Attempt())->runByIdentity($pdo, $foldedPlan, '1000x', ['v' => 9]));
    }

    /** Binary identity is byte for byte: NUL, bytes that are not valid text, and a trailing NUL all count. */
    #[DataProvider('driverModes')]
    public function testBinaryIdentityIsByteExactAcrossEveryByte(bool $emulated, bool $buffered): void
    {
        $table = $this->fixture('bin', 'k VARBINARY(32) NOT NULL PRIMARY KEY, v INT NOT NULL');
        $keys = ["a\0b", "a\0", 'a', "\xff\xfe\x00z", "\xc3\x28", "\xc3\xa9", "\xe9", '', str_repeat("\x00", 5), "line\nbreak"];
        foreach ($keys as $key) {
            $statement = $this->observer->prepare("INSERT INTO `$table` (k, v) VALUES (UNHEX(?), 0)");
            $statement->execute([bin2hex($key)]);
        }
        $pdo = $this->eligible($emulated, $buffered);
        $plan = new Plan($this->schema, $table, ['k' => Domain::binary()], ['v']);

        foreach ($keys as $key) {
            self::assertTrue((new Attempt())->runByIdentity($pdo, $plan, $key, ['v' => 7]), bin2hex($key));
            $changed = array_keys(array_filter($this->map($table, 'HEX(k)', 'v'), static fn(int $value): bool => $value === 7));
            self::assertSame([strtoupper(bin2hex($key))], array_map(strval(...), $changed), 'Exactly the requested bytes changed.');
            $this->observer->exec("UPDATE `$table` SET v = 0");
        }
        self::assertFalse((new Attempt())->runByIdentity($pdo, $plan, "a\0\0", ['v' => 9]));
    }

    /** A complete mixed composite identity: no component alone, in any order, may select a different row. */
    #[DataProvider('driverModes')]
    public function testMixedCompositeIdentityMutatesOnlyTheCompleteIdentity(bool $emulated, bool $buffered): void
    {
        $table = $this->fixture('mixed', 'tenant_id BIGINT UNSIGNED NOT NULL, code VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, token VARBINARY(16) NOT NULL, v INT NOT NULL, PRIMARY KEY (tenant_id, code, token)');
        $rows = [
            ['42', 'ABC-001', "\x01"],
            ['42', 'ABC-001', "\x02"],
            ['42', 'ABC-002', "\x01"],
            ['43', 'ABC-001', "\x01"],
            ['18446744073709551615', 'ABC-001', "\x01"],
        ];
        foreach ($rows as [$tenant, $code, $token]) {
            $this->observer->prepare("INSERT INTO `$table` (tenant_id, code, token, v) VALUES (?, ?, UNHEX(?), 0)")->execute([$tenant, $code, bin2hex($token)]);
        }
        $pdo = $this->eligible($emulated, $buffered);
        $plan = new Plan($this->schema, $table, [
            'tenant_id' => Domain::integer(0, '18446744073709551615'),
            'code' => Domain::text(),
            'token' => Domain::binary(),
        ], ['v']);

        foreach ($rows as $index => [$tenant, $code, $token]) {
            $given = ['token' => $token, 'code' => $code, 'tenant_id' => $tenant === '18446744073709551615' ? $tenant : (int) $tenant];
            self::assertTrue((new Attempt())->runByIdentity($pdo, $plan, $given, ['v' => 7]));
            $expected = [];
            foreach ($rows as [$otherTenant, $otherCode, $otherToken]) {
                $expected["$otherTenant|$otherCode|" . strtoupper(bin2hex($otherToken))] = $otherTenant === $tenant && $otherCode === $code && $otherToken === $token ? 7 : 0;
            }
            self::assertSame($expected, $this->map($table, "CONCAT(tenant_id, '|', code, '|', HEX(token))", 'v'), "Only the complete identity of row $index changed, whatever the other components share.");
            $this->observer->exec("UPDATE `$table` SET v = 0");
        }
        // Each component alone is wrong by one: no other row may answer to it.
        foreach ([['tenant_id' => 41, 'code' => 'ABC-001', 'token' => "\x01"], ['tenant_id' => 42, 'code' => 'ABC-00', 'token' => "\x01"], ['tenant_id' => 42, 'code' => 'ABC-001', 'token' => "\x03"]] as $nearMiss) {
            self::assertFalse((new Attempt())->runByIdentity($pdo, $plan, $nearMiss, ['v' => 9]));
        }
        self::assertFalse((new Attempt())->runByIdentity($pdo, $plan, ['tenant_id' => 42, 'code' => 'ABC-002', 'token' => "\x02"], ['v' => 9]), 'Complete identities that do not exist are missing.');
        self::assertNotContains(9, $this->column($table, 'v', 'tenant_id'));
    }

    /**
     * The Host-reviewed schema is the guarantee: the library does not certify column types, keys or collations. It
     * refuses before the UPDATE only the contradictions that the locked read can show. Here a text identity over an
     * integer column would let the engine coerce '1e3' to 1000, and the returned row comes back as a number, not as
     * the text that the domain promised.
     */
    #[DataProvider('driverModes')]
    public function testADomainContradictionThatTheLockedReadCanShowIsRefusedBeforeAnyUpdate(bool $emulated, bool $buffered): void
    {
        $numeric = $this->fixture('ints_as_text', 'id INT NOT NULL PRIMARY KEY, v INT NOT NULL');
        $this->observer->exec("INSERT INTO `$numeric` (id, v) VALUES (1000, 0)");
        $textual = $this->fixture('text_as_int', 'code VARCHAR(16) NOT NULL PRIMARY KEY, v INT NOT NULL');
        $this->observer->exec("INSERT INTO `$textual` (code, v) VALUES ('5', 0), ('5.0', 0), ('05', 0)");
        $pdo = $this->eligible($emulated, $buffered);

        $textOverInteger = new Attempt();
        $failure = $this->thrownBy(fn() => $textOverInteger->runByIdentity($pdo, new Plan($this->schema, $numeric, ['id' => Domain::text()], ['v']), '1e3', ['v' => 9]));
        self::assertInstanceOf(MatchedMutationExecutionException::class, $failure);
        self::assertSame(Stage::Read, $failure->failureStage);
        self::assertSame([0], $this->column($numeric, 'v', 'id'), 'The engine matched 1000 by coercion, and nothing was written.');
        self::assertSame(Disposition::IdleConfirmed, $textOverInteger->settlement()?->disposition);

        $integerOverText = new Attempt();
        $failure = $this->thrownBy(fn() => $integerOverText->runByIdentity($pdo, new Plan($this->schema, $textual, ['code' => Domain::integer(0, 100)], ['v']), 5, ['v' => 9]));
        self::assertInstanceOf(MatchedMutationExecutionException::class, $failure);
        self::assertSame(Stage::Read, $failure->failureStage);
        self::assertSame([0, 0, 0], $this->column($textual, 'v', 'code'), 'Three different texts all equal 5 numerically; none was written.');
    }

    /**
     * A Host may set PDO::NULL_EMPTY_STRING, which makes the driver return a zero-length string as PHP null even for
     * a NOT NULL column. An existing empty identity is then still the matched row: text keeps the column's equality,
     * binary stays byte for byte, and a control read proves that the transformation really happens. The Host's
     * attribute is never changed by the attempt.
     */
    #[DataProvider('driverModes')]
    public function testAnExistingEmptyIdentityIsMatchedWhenTheHostFetchTurnsEmptyStringsIntoNull(bool $emulated, bool $buffered): void
    {
        $text = $this->fixture('empty_text', 'code VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL PRIMARY KEY, v INT NOT NULL');
        $this->observer->exec("INSERT INTO `$text` (code, v) VALUES ('', 0), ('a', 0), ('b', 0)");
        $binary = $this->fixture('empty_binary', 'k VARBINARY(16) NOT NULL PRIMARY KEY, v INT NOT NULL');
        $this->observer->exec("INSERT INTO `$binary` (k, v) VALUES ('', 0), (0x00, 0), (0x61, 0)");
        $mixed = $this->fixture('empty_mixed', 'tenant_id INT NOT NULL, code VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, token VARBINARY(16) NOT NULL, v INT NOT NULL, PRIMARY KEY (tenant_id, code, token)');
        $this->observer->exec("INSERT INTO `$mixed` (tenant_id, code, token, v) VALUES (1, '', '', 0), (1, 'a', '', 0), (1, '', 0x01, 0), (2, '', '', 0)");
        $pdo = $this->eligible($emulated, $buffered, oracleNulls: PDO::NULL_EMPTY_STRING);

        $control = $pdo->query("SELECT code FROM `$text` WHERE code = ''");
        self::assertInstanceOf(PDOStatement::class, $control);
        self::assertSame([null], $control->fetch(PDO::FETCH_NUM), 'The control read shows the transformation: the empty value is fetched as null.');
        self::assertTrue($control->closeCursor());

        $textPlan = new Plan($this->schema, $text, ['code' => Domain::text()], ['v']);
        foreach ([[7, true], [7, true]] as $round => [$value, $expected]) {
            $attempt = new Attempt();
            self::assertSame($expected, $attempt->runByIdentity($pdo, $textPlan, '', ['v' => $value]), $round === 0 ? 'matched' : 'unchanged and still matched');
            self::assertSame($this->successReceipt(false), $this->receipt($attempt));
            self::assertSame(['' => 7, 'a' => 0, 'b' => 0], $this->map($text, 'code', 'v'), 'Only the empty key changed.');
        }
        self::assertFalse((new Attempt())->runByIdentity($pdo, $textPlan, 'zz', ['v' => 9]));

        $binaryPlan = new Plan($this->schema, $binary, ['k' => Domain::binary()], ['v']);
        self::assertTrue((new Attempt())->runByIdentity($pdo, $binaryPlan, '', ['v' => 7]));
        self::assertSame(['' => 7, '0' => 0, 'a' => 0], $this->map($binary, "CASE WHEN LENGTH(k) = 0 THEN '' WHEN k = 0x00 THEN '0' ELSE 'a' END", 'v'), 'The empty bytes changed, not the NUL neighbour.');
        self::assertFalse((new Attempt())->runByIdentity($pdo, $binaryPlan, "\x00\x00", ['v' => 9]));

        $mixedPlan = new Plan($this->schema, $mixed, ['tenant_id' => Domain::integer(0, 100), 'code' => Domain::text(), 'token' => Domain::binary()], ['v']);
        $attempt = new Attempt();
        self::assertTrue($attempt->runByIdentity($pdo, $mixedPlan, ['token' => '', 'code' => '', 'tenant_id' => 1], ['v' => 7], Ownership::Owned));
        self::assertSame($this->successReceipt(false), $this->receipt($attempt));
        $state = $this->map($mixed, "CONCAT(tenant_id, '|', code, '|', HEX(token))", 'v');
        self::assertEquals(['1||' => 7, '1||01' => 0, '1|a|' => 0, '2||' => 0], $state, 'Only the complete key with empty components changed.');
        self::assertFalse((new Attempt())->runByIdentity($pdo, $mixedPlan, ['tenant_id' => 3, 'code' => '', 'token' => ''], ['v' => 9]));

        $pdo->beginTransaction();
        self::assertTrue((new Attempt())->runByIdentity($pdo, $textPlan, '', ['v' => 8]), 'JoinHost matches the empty key too.');
        self::assertTrue($pdo->rollBack());
        self::assertSame(PDO::NULL_EMPTY_STRING, $pdo->getAttribute(PDO::ATTR_ORACLE_NULLS), 'The Host attribute is untouched.');
    }

    /**
     * Fetch typing bounds what the read can show. With ATTR_STRINGIFY_FETCHES the driver returns every number as text:
     * a correctly declared integer is still proven exactly, while a text domain over a numeric column returns a
     * string that the fetch cannot tell from real text. That case is outside the library's proof and stays the
     * Host-reviewed schema's responsibility, which is why it is pinned here and documented rather than claimed.
     */
    #[DataProvider('driverModes')]
    public function testStringifiedFetchesKeepTheIntegerProofAndMarkTheLimitOfTheTextProof(bool $emulated, bool $buffered): void
    {
        $unsigned = $this->fixture('stringified_ints', 'id BIGINT UNSIGNED NOT NULL PRIMARY KEY, v INT NOT NULL');
        $this->observer->exec("INSERT INTO `$unsigned` (id, v) VALUES (9007199254740993, 0), (18446744073709551615, 0)");
        $numeric = $this->fixture('stringified_numeric_as_text', 'id INT NOT NULL PRIMARY KEY, v INT NOT NULL');
        $this->observer->exec("INSERT INTO `$numeric` (id, v) VALUES (1000, 0)");
        $pdo = $this->eligible($emulated, $buffered, stringify: true);

        $plan = new Plan($this->schema, $unsigned, ['id' => Domain::integer(0, '18446744073709551615')], ['v']);
        self::assertTrue((new Attempt())->runByIdentity($pdo, $plan, '18446744073709551615', ['v' => 5]));
        self::assertSame([0, 5], $this->column($unsigned, 'v', 'id'), 'The integer proof holds when the driver returns text.');
        self::assertFalse((new Attempt())->runByIdentity($pdo, $plan, '18446744073709551614', ['v' => 6]));

        $contradicting = new Plan($this->schema, $numeric, ['id' => Domain::text()], ['v']);
        $attempt = new Attempt();
        self::assertTrue($attempt->runByIdentity($pdo, $contradicting, '1e3', ['v' => 9]), 'A stringified number cannot be told from text by the fetch.');
        self::assertSame([9], $this->column($numeric, 'v', 'id'), 'The engine coerced 1e3 to 1000: this is the boundary of the proof, not a guarantee.');
    }

    /** A declared identity that is not actually unique is caught by the locked read, before the UPDATE. */
    public function testTwoMatchingRowsAreRefusedBeforeTheUpdate(): void
    {
        $table = $this->fixture('dup', 'k INT NOT NULL, n INT NOT NULL, v INT NOT NULL, KEY (k)');
        $this->observer->exec("INSERT INTO `$table` (k, n, v) VALUES (1, 1, 0), (1, 2, 0)");
        $pdo = $this->eligible(false, true);
        $attempt = new Attempt();

        $failure = $this->thrownBy(fn() => $attempt->runByIdentity($pdo, new Plan($this->schema, $table, ['k' => Domain::integer(0, 100)], ['v']), 1, ['v' => 9]));

        self::assertInstanceOf(MatchedMutationExecutionException::class, $failure);
        self::assertSame(Stage::Read, $failure->failureStage);
        self::assertSame([0, 0], $this->column($table, 'v', 'n'));
        self::assertSame(Disposition::IdleConfirmed, $attempt->settlement()?->disposition);
    }

    /** @return iterable<string, array{string}> */
    public static function isolationLevels(): iterable
    {
        yield 'READ COMMITTED' => ['READ COMMITTED'];
        yield 'REPEATABLE READ' => ['REPEATABLE READ'];
    }

    /**
     * Absence holds at the locked read and never becomes a false match. Under READ COMMITTED a later insert
     * succeeds and its row is never touched by the earlier false. Under REPEATABLE READ the gap lock is kept
     * until the Host transaction ends or InnoDB releases it with the local undo, so the outcome is compared with
     * the same raw savepoint undo on the same engine and index, as the published contract leaves that release
     * to InnoDB.
     */
    #[DataProvider('isolationLevels')]
    public function testAbsenceHoldsAtTheLockedReadAndNeverBecomesAFalseMatch(string $isolation): void
    {
        $table = $this->rules();
        $retained = $isolation === 'REPEATABLE READ' && $this->gapRetainedAfterNativeUndo($table);
        $pdo = $this->eligible(false, true, isolation: $isolation);
        self::assertTrue($pdo->beginTransaction());
        $attempt = new Attempt();

        self::assertFalse($attempt->runByIdentity($pdo, $this->rulesPlan($table), ['st' => 'user', 'sid' => '42', 'dk' => 'country', 'dv' => 'EG'], ['effect' => 'deny']));
        self::assertSame('HOST_ACTIVE_CONFIRMED', $this->receipt($attempt)['disposition']);

        $contender = $this->connect();
        $contender->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $insert = $contender->prepare("INSERT INTO `$table` (st, sid, dk, dv, effect, lifecycle) VALUES ('user', '42', 'country', 'EG', 'allow', 'active')");
        try {
            if ($retained) {
                $error = self::failureOf(static fn() => $insert->execute());
                self::assertSame(1205, self::driverCode($error), 'The engine still holds the gap, as it does after the raw undo.');
            } else {
                self::assertTrue($insert->execute(), 'The absence is not held open after the undo.');
                self::assertSame('allow', $this->effectOf($table, 'EG'), 'The contender row was never mutated by the earlier false.');
            }
        } finally {
            self::assertTrue($pdo->rollBack());
        }
        if ($retained) {
            self::assertTrue($insert->execute(), 'The rival can insert once the Host transaction ends.');
        }
        self::assertSame('allow', $this->effectOf($table, 'EG'));
    }

    /** Measures gap retention after a raw savepoint undo, with no package code, on the same engine, index and isolation. */
    private function gapRetainedAfterNativeUndo(string $table): bool
    {
        $native = $this->eligible(false, true, isolation: 'REPEATABLE READ');
        $writer = $this->connect();
        $writer->exec('SET SESSION innodb_lock_wait_timeout = 1');
        self::assertTrue($native->beginTransaction());
        try {
            self::assertSame(0, $native->exec('SAVEPOINT gap_control'));
            $read = $native->prepare("SELECT st FROM `$table` WHERE st = 'user' AND sid = '42' AND dk = 'country' AND dv = 'EG' FOR UPDATE");
            self::assertTrue($read->execute());
            self::assertSame([], $read->fetchAll());
            self::assertTrue($read->closeCursor());
            self::assertSame(0, $native->exec('ROLLBACK TO SAVEPOINT gap_control'));
            self::assertSame(0, $native->exec('RELEASE SAVEPOINT gap_control'));
            try {
                self::assertSame(1, $writer->exec("INSERT INTO `$table` (st, sid, dk, dv, effect, lifecycle) VALUES ('user', '42', 'country', 'EG', 'allow', 'active')"));
            } catch (PDOException $error) {
                self::assertSame(1205, self::driverCode($error));

                return true;
            }
            self::assertSame(1, $writer->exec("DELETE FROM `$table` WHERE dv = 'EG'"));

            return false;
        } finally {
            self::assertTrue($native->rollBack());
        }
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function contendingWriters(): iterable
    {
        yield 'delete: the identity is gone' => ['delete', 'NO MATCH', '', ''];
        yield 'update by another effect: the row stays and is matched' => ['update', 'MATCHED', 'deny', 'user'];
        yield 'replace: deleted and re-created under a new surrogate key' => ['replace', 'MATCHED', 'deny', 'user'];
    }

    /**
     * A real worker blocks on the locked read while a contending writer holds the row. When the writer commits, the
     * outcome follows the row that then carries the identity, including a re-created one, and never a stale row.
     */
    #[DataProvider('contendingWriters')]
    public function testRealLockWaitFollowsTheRowThatCarriesTheIdentityAfterTheWriterCommits(string $kind, string $result, string $effect, string $unused): void
    {
        $table = $this->rules();
        $oldId = $this->insertRule($table, ['user', '42', 'country', 'EG'], 'allow');
        $writer = $this->connect();
        self::assertTrue($writer->beginTransaction());
        $partner = null;
        try {
            self::assertSame(1, $writer->exec(match ($kind) {
                'update' => "UPDATE `$table` SET lifecycle = 'inactive' WHERE id = $oldId",
                default => "DELETE FROM `$table` WHERE id = $oldId",
            }));
            if ($kind === 'replace') {
                self::assertSame(1, $writer->exec("INSERT INTO `$table` (st, sid, dk, dv, effect, lifecycle) VALUES ('user', '42', 'country', 'EG', 'allow', 'active')"));
            }
            $partner = PartnerProcess::start([PHP_BINARY, __DIR__ . '/MatchedIdentityPartner.php', $table, 'deny']);
            $ready = $partner->readLine(10.0);
            self::assertMatchesRegularExpression('/\AREADY [0-9]+\z/', $ready);
            $partner->writeLine('GO');
            $this->awaitLockingRead(substr($ready, strlen('READY ')), $table);
            self::assertTrue($writer->commit());
            self::assertSame($result, $partner->readLine(10.0));
            $state = $this->fetchRows($this->observer->query("SELECT id, effect, lifecycle FROM `$table`"));
            if ($kind === 'delete') {
                self::assertSame([], $state);
            } else {
                self::assertCount(1, $state);
                self::assertSame($effect, $state[0][1] ?? null);
                self::assertSame($kind === 'replace', $this->intOf($state[0][0] ?? null) !== $oldId, 'The replaced identity is a different row.');
            }
        } finally {
            if ($writer->inTransaction()) {
                $writer->rollBack();
            }
            $partner?->stop();
        }
    }

    /** A real lock-wait timeout at the locked read is reported by the engine's own code and leaves nothing written. */
    public function testRealLockWaitTimeoutAtTheLockedReadKeepsTheEngineDiagnostic(): void
    {
        $table = $this->rules();
        $id = $this->insertRule($table, ['user', '42', 'country', 'EG'], 'allow');
        $writer = $this->connect();
        self::assertTrue($writer->beginTransaction());
        try {
            self::assertSame(1, $writer->exec("UPDATE `$table` SET lifecycle = 'inactive' WHERE id = $id"));
            $pdo = $this->eligible(false, true);
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
            $attempt = new Attempt();

            $failure = $this->thrownBy(fn() => $attempt->runByIdentity($pdo, $this->rulesPlan($table), ['st' => 'user', 'sid' => '42', 'dk' => 'country', 'dv' => 'EG'], ['effect' => 'deny']));

            self::assertInstanceOf(PDOException::class, $failure, 'The original driver throwable escapes unchanged.');
            self::assertSame(1205, $failure->errorInfo[1] ?? null);
            $receipt = $attempt->settlement();
            self::assertNotNull($receipt);
            self::assertSame(Stage::Read, $receipt->failureStage);
            self::assertSame(1205, $receipt->driverCode);
            self::assertNotSame(Effect::Committed, $receipt->operationOutcome);
        } finally {
            $writer->rollBack();
        }
        self::assertSame('allow', $this->effectOf($table, 'EG'));
    }

    /** @return iterable<string, array{int}> */
    public static function completionTypes(): iterable
    {
        yield 'NO_CHAIN' => [0];
        yield 'CHAIN' => [1];
        yield 'RELEASE' => [2];
    }

    /** The automatic Owned end never chains and never releases the session, whatever completion_type the Host set. */
    #[DataProvider('completionTypes')]
    public function testAutomaticOwnedEndKeepsTheSameIdleSessionUnderEveryCompletionType(int $completionType): void
    {
        $table = $this->rules();
        $this->insertRule($table, ['user', '42', 'country', 'EG'], 'allow');
        $pdo = $this->eligible(false, true);
        $session = $this->scalar($pdo, 'SELECT CONNECTION_ID()');
        $pdo->exec('SET SESSION completion_type = ' . $completionType);

        self::assertTrue((new Attempt())->runByIdentity($pdo, $this->rulesPlan($table), ['st' => 'user', 'sid' => '42', 'dk' => 'country', 'dv' => 'EG'], ['effect' => 'deny']));

        self::assertFalse($pdo->inTransaction());
        self::assertSame($session, $this->scalar($pdo, 'SELECT CONNECTION_ID()'), 'The explicit end must not release the session.');
        self::assertSame(['NO_CHAIN', 'CHAIN', 'RELEASE'][$completionType], $this->scalar($pdo, 'SELECT @@SESSION.completion_type'));
        self::assertSame('deny', $this->effectOf($table, 'EG'));
    }

    /**
     * A real constraint failure inside an Owned UPDATE is rolled back without chaining a new transaction or
     * releasing the session, under every session completion_type the Host may have set.
     */
    #[DataProvider('completionTypes')]
    public function testOwnedConstraintFailureEndsWithoutChainOrReleaseUnderEveryCompletionType(int $completionType): void
    {
        $table = $this->fixture('owned_failure', 'id INT NOT NULL PRIMARY KEY, label VARCHAR(8) NOT NULL UNIQUE, v INT NOT NULL');
        $this->observer->exec("INSERT INTO `$table` (id, label, v) VALUES (1, 'a', 0), (2, 'b', 0)");
        $pdo = $this->eligible(false, true);
        $session = $this->scalar($pdo, 'SELECT CONNECTION_ID()');
        $pdo->exec('SET SESSION completion_type = ' . $completionType);
        $attempt = new Attempt();

        $failure = $this->thrownBy(fn() => $attempt->runByIdentity($pdo, new Plan($this->schema, $table, ['id' => Domain::integer(1, 10)], ['label']), 2, ['label' => 'a'], Ownership::Owned));

        self::assertInstanceOf(PDOException::class, $failure, 'The original driver failure escapes unchanged.');
        self::assertSame(['23000', 1062], [$failure->errorInfo[0] ?? null, $failure->errorInfo[1] ?? null]);
        $receipt = $attempt->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Effect::RolledBack, $receipt->operationOutcome);
        self::assertSame(Transaction::RolledBack, $receipt->transactionOutcome);
        self::assertSame(Disposition::IdleConfirmed, $receipt->disposition);
        self::assertSame(Stage::Update, $receipt->failureStage);
        self::assertSame(['23000', 1062], [$receipt->sqlState, $receipt->driverCode]);
        self::assertFalse($pdo->inTransaction(), 'No chained transaction was started.');
        self::assertSame($session, $this->scalar($pdo, 'SELECT CONNECTION_ID()'), 'The session was not released.');
        self::assertSame(['NO_CHAIN', 'CHAIN', 'RELEASE'][$completionType], $this->scalar($pdo, 'SELECT @@SESSION.completion_type'));
        self::assertSame(['a', 'b'], $this->labels($table), 'Nothing was written.');
        // The settled connection is usable at once, and a fresh attempt on it succeeds.
        self::assertTrue((new Attempt())->runByIdentity($pdo, new Plan($this->schema, $table, ['id' => Domain::integer(1, 10)], ['label']), 2, ['label' => 'c'], Ownership::Owned));
        self::assertFalse($pdo->inTransaction());
        self::assertSame(['a', 'c'], $this->labels($table));
    }

    /** @return iterable<string, array{int, bool, bool}> */
    public static function errorModes(): iterable
    {
        foreach (self::driverModes() as $driver => [$emulated, $buffered]) {
            yield "exception, $driver" => [PDO::ERRMODE_EXCEPTION, $emulated, $buffered];
            yield "silent, $driver" => [PDO::ERRMODE_SILENT, $emulated, $buffered];
            yield "warning, $driver" => [PDO::ERRMODE_WARNING, $emulated, $buffered];
        }
    }

    /**
     * A unique-key violation in the UPDATE keeps the engine's own SQLSTATE and driver code in every error mode, the
     * identity row and the Host's earlier work survive the local undo, and the receipt names the stage.
     */
    #[DataProvider('errorModes')]
    public function testConstraintDiagnosticsStayDistinctInEveryErrorModeAndDriverMode(int $mode, bool $emulated, bool $buffered): void
    {
        $table = $this->fixture('unique', 'id INT NOT NULL PRIMARY KEY, label VARCHAR(8) NOT NULL UNIQUE, v INT NOT NULL');
        $this->observer->exec("INSERT INTO `$table` (id, label, v) VALUES (1, 'a', 0), (2, 'b', 0)");
        $pdo = $this->eligible($emulated, $buffered, $mode);
        self::assertTrue($pdo->beginTransaction());
        self::assertSame(1, $pdo->exec("UPDATE `$table` SET v = 5 WHERE id = 1"));
        $attempt = new Attempt();
        $warnings = 0;
        set_error_handler(static function () use (&$warnings): bool {
            ++$warnings;

            return true;
        });
        try {
            $failure = $this->thrownBy(fn() => $attempt->runByIdentity($pdo, new Plan($this->schema, $table, ['id' => Domain::integer(1, 10)], ['label']), 2, ['label' => 'a']));
        } finally {
            restore_error_handler();
        }

        self::assertInstanceOf($mode === PDO::ERRMODE_EXCEPTION ? PDOException::class : MatchedMutationExecutionException::class, $failure);
        $receipt = $attempt->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Stage::Update, $receipt->failureStage);
        self::assertSame(['23000', 1062], [$receipt->sqlState, $receipt->driverCode]);
        self::assertSame(Effect::LocalUndone, $receipt->operationOutcome);
        self::assertSame(Disposition::HostActiveConfirmed, $receipt->disposition);
        self::assertSame($mode === PDO::ERRMODE_WARNING ? 1 : 0, $warnings > 0 ? 1 : 0);
        self::assertSame([5, 0], $this->valuesOn($pdo, $table), 'The Host work before the attempt survived the local undo.');
        self::assertSame($buffered, (bool) $pdo->getAttribute(Mysql::ATTR_USE_BUFFERED_QUERY), 'The attempt never reconfigured the driver.');
        self::assertSame($emulated, (bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));
        // The cursor of the failed statement was released: another statement runs at once, with no stale result set.
        self::assertSame([5, 0], $this->valuesOn($pdo, $table));
        self::assertTrue($pdo->rollBack());
    }

    /** @return iterable<string, array{Ownership|null, bool}> */
    public static function reentryPaths(): iterable
    {
        yield 'automatic Owned' => [null, false];
        yield 'explicit Owned' => [Ownership::Owned, false];
        yield 'automatic JoinHost' => [null, true];
        yield 'explicit JoinHost' => [Ownership::JoinHost, true];
    }

    /**
     * A Host warning handler runs inside the real driver call of an identity attempt in ERRMODE_WARNING. It stays
     * installed until the attempt has settled, re-enters through the running object, a new identity attempt and a
     * published-path attempt on the same PDO, and then throws its own object. Every re-entry is refused without
     * touching the database or the original claim, and the first Throwable survives with its identity.
     */
    #[DataProvider('reentryPaths')]
    public function testAWarningHandlerThatReentersCannotReuseTheClaimedPdoAndItsThrowableSurvives(?Ownership $ownership, bool $joined): void
    {
        $table = $this->fixture('reentry', 'id INT NOT NULL PRIMARY KEY, label VARCHAR(8) NOT NULL UNIQUE, v INT NOT NULL');
        $this->observer->exec("INSERT INTO `$table` (id, label, v) VALUES (1, 'a', 0), (2, 'b', 0)");
        $pdo = $this->eligible(false, true, PDO::ERRMODE_WARNING);
        if ($joined) {
            self::assertTrue($pdo->beginTransaction());
        }
        $plan = new Plan($this->schema, $table, ['id' => Domain::integer(1, 10)], ['label']);
        $legacyPlan = new SafeMatchedMutationPlan($this->schema, $table, 'id', ['label']);
        $running = new Attempt();
        $identityRival = new Attempt();
        $legacyRival = new Attempt();
        $original = new RuntimeException('The Host warning handler refused the driver operation.');
        $calls = 0;
        $refusals = [];
        set_error_handler(static function () use ($pdo, $plan, $legacyPlan, $running, $identityRival, $legacyRival, $original, &$calls, &$refusals): never {
            ++$calls;
            self::assertNull($running->settlement(), 'The running attempt has no receipt yet.');
            try {
                $running->runByIdentity($pdo, $plan, 1, ['label' => 'x']);
                self::fail('A running attempt cannot start again.');
            } catch (LogicException) {
                $refusals[] = 'running object';
                self::assertNull($running->settlement());
            }
            try {
                $identityRival->runByIdentity($pdo, $plan, 1, ['label' => 'x']);
                self::fail('A rival identity attempt cannot acquire the claimed PDO.');
            } catch (InvalidTransactionConfigurationException) {
                $refusals[] = 'identity rival';
                self::assertSame(Disposition::NoAccess, $identityRival->settlement()?->disposition);
            }
            try {
                $legacyRival->run($pdo, $legacyPlan, 1, ['label' => 'y'], Ownership::Owned);
                self::fail('A rival published-path attempt cannot acquire the claimed PDO.');
            } catch (InvalidTransactionConfigurationException) {
                $refusals[] = 'published rival';
                self::assertSame(Disposition::NoAccess, $legacyRival->settlement()?->disposition);
            }

            throw $original;
        }, E_WARNING);
        try {
            try {
                $running->runByIdentity($pdo, $plan, 2, ['label' => 'a'], $ownership);
                self::fail('The warning handler threw, so the attempt cannot succeed.');
            } catch (RuntimeException $caught) {
                self::assertSame($original, $caught, 'The first Throwable is the handler object, unchanged.');
            }
        } finally {
            restore_error_handler();
        }

        self::assertSame(1, $calls, 'The handler ran inside the driver call of the UPDATE.');
        self::assertSame(['running object', 'identity rival', 'published rival'], $refusals);
        $receipt = $running->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Stage::Update, $receipt->failureStage);
        self::assertNull($receipt->driverCode, 'A Host throwable is never turned into a driver diagnostic.');
        self::assertSame($joined ? Effect::LocalUndone : Effect::RolledBack, $receipt->operationOutcome);
        self::assertSame($joined ? Disposition::HostActiveConfirmed : Disposition::IdleConfirmed, $receipt->disposition);
        self::assertSame($joined, $pdo->inTransaction());
        self::assertSame([0, 0], $this->column($table, 'v', 'id'));
        self::assertSame(['a', 'b'], $this->labels($table), 'Nothing the rivals or the failed UPDATE attempted was written.');
        // Settled and confirmed, the claim was released: a fresh attempt on the same PDO can run again.
        self::assertTrue((new Attempt())->runByIdentity($pdo, $plan, 1, ['label' => 'z'], $ownership));
        if ($joined) {
            self::assertTrue($pdo->rollBack());
        }
    }

    /**
     * A real DISCARD_REQUIRED: the server connection of a Host transaction is killed before the attempt. The claim is
     * retained and sticky, so neither entry point, nor the used instance, can run on that PDO, and no later call
     * reaches the driver (each is refused as a configuration or lifecycle error, never as a driver failure).
     */
    public function testRetirementRequiredByATransportLossIsStickyForEveryEntryPoint(): void
    {
        $table = $this->fixture('retire', 'id INT NOT NULL PRIMARY KEY, v INT NOT NULL');
        $this->observer->exec("INSERT INTO `$table` (id, v) VALUES (1, 0)");
        $pdo = $this->eligible(false, true);
        self::assertTrue($pdo->beginTransaction());
        $this->observer->exec('KILL ' . (int) $this->scalar($pdo, 'SELECT CONNECTION_ID()'));
        $plan = new Plan($this->schema, $table, ['id' => Domain::integer(1, 10)], ['v']);
        $first = new Attempt();

        $failure = $this->thrownBy(fn() => $first->runByIdentity($pdo, $plan, 1, ['v' => 9]));

        self::assertInstanceOf(Throwable::class, $failure);
        $receipt = $first->settlement();
        self::assertNotNull($receipt);
        self::assertSame(Disposition::DiscardRequired, $receipt->disposition);
        self::assertSame(Effect::NotRun, $receipt->operationOutcome);
        self::assertSame(Stage::Probe, $receipt->failureStage);
        self::assertTrue(TransactionConnectionClaim::exists($pdo), 'The claim is retained: the PDO is retired.');

        $followUps = [
            'identity attempt, automatic' => fn() => (new Attempt())->runByIdentity($pdo, $plan, 1, ['v' => 9]),
            'identity attempt, explicit JoinHost' => fn() => (new Attempt())->runByIdentity($pdo, $plan, 1, ['v' => 9], Ownership::JoinHost),
            'identity attempt, explicit Owned' => fn() => (new Attempt())->runByIdentity($pdo, $plan, 1, ['v' => 9], Ownership::Owned),
            'published attempt' => fn() => (new Attempt())->run($pdo, new SafeMatchedMutationPlan($this->schema, $table, 'id', ['v']), 1, ['v' => 9], Ownership::Owned),
        ];
        foreach ($followUps as $label => $followUp) {
            $denied = $this->thrownBy($followUp);
            self::assertInstanceOf(InvalidTransactionConfigurationException::class, $denied, $label);
        }
        $reused = $this->thrownBy(fn() => $first->runByIdentity($pdo, $plan, 1, ['v' => 9]));
        self::assertInstanceOf(LogicException::class, $reused, 'The used instance is one-shot.');
        self::assertSame($receipt, $first->settlement(), 'The first receipt is kept.');
        self::assertSame([0], $this->column($table, 'v', 'id'));
    }

    /** @return iterable<string, array{string, string, bool, bool}> */
    public static function absenceWindows(): iterable
    {
        foreach (['READ COMMITTED' => 'gap-open', 'REPEATABLE READ' => 'gap-blocked'] as $isolation => $gap) {
            foreach (['Owned' => 'ROLLBACK AND NO CHAIN NO RELEASE', 'JoinHost' => 'ROLLBACK TO SAVEPOINT'] as $path => $control) {
                foreach (['native buffered' => [false, true], 'emulated unbuffered' => [true, false]] as $driver => [$emulated, $buffered]) {
                    yield "$isolation / $path / $driver" => [$isolation, $path, $emulated, $buffered];
                }
            }
        }
    }

    /**
     * The competitor row arrives inside the real window: after the empty locked read has been answered and before the
     * absence settlement reaches the server, in a deterministic order imposed by a relay on the PDO's own connection.
     * Under READ COMMITTED the insert succeeds in the window and its row is never mutated by the earlier false. Under
     * REPEATABLE READ the held gap blocks the insert for as long as the window is open.
     */
    #[DataProvider('absenceWindows')]
    public function testACompetingInsertInsideTheAbsenceWindowIsNeverMutated(string $isolation, string $path, bool $emulated, bool $buffered): void
    {
        $table = $this->rules();
        $joined = $path === 'JoinHost';
        $repeatable = $isolation === 'REPEATABLE READ';
        $retained = $repeatable && $joined && $this->gapRetainedAfterNativeUndo($table);
        $relay = PartnerProcess::start([
            PHP_BINARY,
            dirname(__DIR__) . '/Support/SnapshotEndResponseProxy.php',
            $joined ? 'ROLLBACK TO SAVEPOINT' : 'ROLLBACK AND NO CHAIN NO RELEASE',
            'identity-arrival',
            $table,
            'identity',
            $repeatable ? 'gap-blocked' : 'gap-open',
        ]);
        $pdo = null;
        try {
            $ready = $relay->readLine(10.0);
            self::assertMatchesRegularExpression('/\AREADY 127\.0\.0\.1:[0-9]+\z/', $ready);
            $pdo = $this->eligible($emulated, $buffered, isolation: $isolation, relayPort: substr($ready, strlen('READY 127.0.0.1:')));
            if ($joined) {
                self::assertTrue($pdo->beginTransaction());
            }
            $attempt = new Attempt();

            self::assertFalse($attempt->runByIdentity($pdo, $this->rulesPlan($table), ['st' => 'user', 'sid' => '42', 'dk' => 'country', 'dv' => 'EG'], ['effect' => 'deny'], $joined ? Ownership::JoinHost : Ownership::Owned));

            self::assertSame($repeatable ? 'INSERT TIMED OUT AFTER LOCKING READ' : 'ARRIVAL AFTER LOCKING READ', $relay->readLine(10.0));
            self::assertSame([
                'operationOutcome' => 'NO_MATCH',
                'transactionOutcome' => $joined ? 'HOST_ACTIVE' : 'ROLLED_BACK',
                'disposition' => $joined ? 'HOST_ACTIVE_CONFIRMED' : 'IDLE_CONFIRMED',
                'failureStage' => null,
                'sqlState' => null,
                'driverCode' => null,
            ], $this->receipt($attempt));
            self::assertSame($joined, $pdo->inTransaction());
            self::assertSame($repeatable ? '' : 'allow', $this->effectOf($table, 'EG'), $repeatable ? 'The held gap kept the rival out of the window.' : 'The rival row arrived in the window and was never touched by the false.');
            if ($repeatable) {
                $rival = $this->connect();
                $rival->exec('SET SESSION innodb_lock_wait_timeout = 1');
                $insert = $rival->prepare("INSERT INTO `$table` (st, sid, dk, dv, effect, lifecycle) VALUES ('user', '42', 'country', 'EG', 'allow', 'active')");
                if ($retained) {
                    self::assertSame(1205, self::driverCode(self::failureOf(static fn() => $insert->execute())), 'InnoDB keeps the gap after the local undo, as after the same raw undo.');
                    self::assertTrue($pdo->rollBack());
                }
                self::assertTrue($insert->execute(), 'The rival can insert once the lock is released.');
                self::assertSame('allow', $this->effectOf($table, 'EG'));
            }
            if ($joined && $pdo->inTransaction()) {
                self::assertTrue($pdo->rollBack());
            }
        } finally {
            $pdo = null;
            $relay->stop();
        }
    }

    /**
     * Unbuffered results are the one mode in which a cursor left open blocks the next statement on the connection.
     * The control proves that hazard exists on this driver and engine, so that the attempt's later success is
     * evidence that it drained and released its own cursors without reconfiguring the connection.
     */
    #[DataProvider('driverModes')]
    public function testUnbufferedCursorIsReleasedByTheAttemptWhileAnOpenOneWouldBlockTheConnection(bool $emulated, bool $buffered): void
    {
        $table = $this->fixture('cursor', 'id INT NOT NULL PRIMARY KEY, v INT NOT NULL');
        $this->observer->exec("INSERT INTO `$table` (id, v) VALUES (1, 0), (2, 0)");
        $plan = new Plan($this->schema, $table, ['id' => Domain::integer(1, 10)], ['v']);
        $pdo = $this->eligible($emulated, $buffered);

        self::assertTrue((new Attempt())->runByIdentity($pdo, $plan, 1, ['v' => 5]));
        self::assertFalse((new Attempt())->runByIdentity($pdo, $plan, 3, ['v' => 5]));
        $next = $pdo->query("SELECT COUNT(*) FROM `$table`");
        self::assertInstanceOf(PDOStatement::class, $next, 'The connection is immediately usable after the attempts.');
        self::assertSame('2', (string) $next->fetchColumn());
        self::assertTrue($next->closeCursor());
        self::assertSame($buffered, (bool) $pdo->getAttribute(Mysql::ATTR_USE_BUFFERED_QUERY));
        self::assertSame($emulated, (bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));

        if (!$buffered) {
            $control = $this->eligible($emulated, false);
            $open = $control->query("SELECT id FROM `$table` ORDER BY id");
            self::assertInstanceOf(PDOStatement::class, $open);
            self::assertNotFalse($open->fetch(), 'One row was read; the cursor stays open on the second.');
            $blocked = $this->thrownBy(static fn() => $control->query('SELECT 1'));
            self::assertInstanceOf(PDOException::class, $blocked, 'An unbuffered cursor left open does block the connection.');
            self::assertSame(2014, $blocked->errorInfo[1] ?? null);
            self::assertTrue($open->closeCursor());
        }
    }

    // -- fixtures and helpers -------------------------------------------------------------------------------------

    /** Creates the Eligibility-shaped four-column binary identity table. */
    private function rules(): string
    {
        return $this->fixture('rules', 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, st VARBINARY(64) NOT NULL, sid VARBINARY(191) NOT NULL, dk VARBINARY(64) NOT NULL, dv VARBINARY(255) NOT NULL, effect VARBINARY(5) NOT NULL, lifecycle VARBINARY(8) NOT NULL, UNIQUE KEY uq (st, sid, dk, dv)');
    }

    private function fixture(string $suffix, string $definition): string
    {
        $name = 'it_' . bin2hex(random_bytes(6)) . '_' . $suffix;
        $this->observer->exec("CREATE TABLE `$name` ($definition) ENGINE=InnoDB");
        $this->fixtures[] = $name;

        return $name;
    }

    /** @param array{string, string, string, string} $identity */
    private function insertRule(string $table, array $identity, string $effect): int
    {
        $this->observer->prepare("INSERT INTO `$table` (st, sid, dk, dv, effect, lifecycle) VALUES (?, ?, ?, ?, ?, 'active')")->execute([...$identity, $effect]);

        return (int) $this->observer->lastInsertId();
    }

    private function rulesPlan(string $table): Plan
    {
        $binary = Domain::binary();

        return new Plan($this->schema, $table, ['st' => $binary, 'sid' => $binary, 'dk' => $binary, 'dv' => $binary], ['effect']);
    }

    /**
     * Eligible connections are deliberately not registered with the base cleanup: it would issue rollback on
     * retired or killed connections.
     */
    private function eligible(
        bool $emulated,
        bool $buffered,
        int $errorMode = PDO::ERRMODE_EXCEPTION,
        bool $foundRows = false,
        string $isolation = 'READ COMMITTED',
        ?string $relayPort = null,
        bool $stringify = false,
        ?int $oracleNulls = null,
    ): PDO {
        $dsn = 'mysql:host=' . ($relayPort === null ? self::setting('HOST') : '127.0.0.1')
            . ';port=' . ($relayPort ?? self::setting('PORT')) . ';dbname=' . self::setting('DATABASE') . ';charset=utf8mb4';
        $pdo = new PDO($dsn, self::setting('USER'), self::setting('PASSWORD'), [
            PDO::ATTR_ERRMODE => $errorMode,
            PDO::ATTR_EMULATE_PREPARES => $emulated,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_TIMEOUT => 10,
            PDO::ATTR_STRINGIFY_FETCHES => $stringify,
            Mysql::ATTR_FOUND_ROWS => $foundRows,
            Mysql::ATTR_MULTI_STATEMENTS => false,
            Mysql::ATTR_USE_BUFFERED_QUERY => $buffered,
        ]);
        if ($oracleNulls !== null) {
            // A Host setting made at construction, as the library never changes the Host's attributes.
            $pdo->setAttribute(PDO::ATTR_ORACLE_NULLS, $oracleNulls);
        }
        $pdo->exec("SET SESSION TRANSACTION ISOLATION LEVEL {$isolation}");
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");

        return $pdo;
    }

    /** @return list<mixed> */
    private function sessionSettings(PDO $pdo): array
    {
        $statement = $pdo->query(self::SESSION_PROBE);
        self::assertInstanceOf(PDOStatement::class, $statement);
        $row = $statement->fetch(PDO::FETCH_NUM);
        $statement->closeCursor();
        self::assertIsArray($row);

        return $row;
    }

    /** @return array<string, string|int|null> */
    private function successReceipt(bool $joined): array
    {
        return [
            'operationOutcome' => $joined ? 'PENDING_HOST' : 'COMMITTED',
            'transactionOutcome' => $joined ? 'HOST_ACTIVE' : 'COMMITTED',
            'disposition' => $joined ? 'HOST_ACTIVE_CONFIRMED' : 'IDLE_CONFIRMED',
            'failureStage' => null,
            'sqlState' => null,
            'driverCode' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function receipt(Attempt $attempt): array
    {
        $receipt = $attempt->settlement();
        self::assertNotNull($receipt);

        return $receipt->jsonSerialize();
    }

    private function effectOf(string $table, string $dv): string
    {
        $statement = $this->observer->prepare("SELECT effect FROM `$table` WHERE dv = ?");
        $statement->execute([$dv]);
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : '';
    }

    private function rowCount(string $table): int
    {
        return (int) $this->scalar($this->observer, "SELECT COUNT(*) FROM `$table`");
    }

    /** @return list<int> The v column ordered by the key column. */
    private function column(string $table, string $column, string $order): array
    {
        $statement = $this->observer->query("SELECT `$column` FROM `$table` ORDER BY `$order`");
        self::assertInstanceOf(PDOStatement::class, $statement);

        return array_values(array_map(static fn(mixed $value): int => is_numeric($value) ? (int) $value : 0, $statement->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return array<string, int> */
    private function map(string $table, string $keyExpression, string $valueColumn): array
    {
        $map = [];
        foreach ($this->fetchRows($this->observer->query("SELECT $keyExpression, `$valueColumn` FROM `$table`")) as $row) {
            $map[$this->textOf($row[0] ?? null)] = $this->intOf($row[1] ?? null);
        }

        return $map;
    }

    /** @return list<string> The label column ordered by the key column. */
    private function labels(string $table): array
    {
        $statement = $this->observer->query("SELECT label FROM `$table` ORDER BY id");
        self::assertInstanceOf(PDOStatement::class, $statement);

        return array_values(array_map(static fn(mixed $value): string => is_string($value) ? $value : '', $statement->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return list<int> */
    private function valuesOn(PDO $pdo, string $table): array
    {
        $statement = $pdo->query("SELECT v FROM `$table` ORDER BY id");
        self::assertInstanceOf(PDOStatement::class, $statement);

        return array_values(array_map(static fn(mixed $value): int => is_numeric($value) ? (int) $value : 0, $statement->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return list<array<array-key, mixed>> */
    private function fetchRows(PDOStatement|false $statement): array
    {
        self::assertInstanceOf(PDOStatement::class, $statement);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as $row) {
            self::assertIsArray($row);
            $rows[] = $row;
        }

        return $rows;
    }

    private function intOf(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function textOf(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function awaitLockingRead(string $connectionId, string $table): void
    {
        $deadline = hrtime(true) + 8_000_000_000;
        do {
            $active = $this->observer->query('SHOW FULL PROCESSLIST');
            self::assertInstanceOf(PDOStatement::class, $active);
            /** @var list<array<string, mixed>> $rows */
            $rows = $active->fetchAll(PDO::FETCH_ASSOC);
            self::assertTrue($active->closeCursor());
            foreach ($rows as $row) {
                $id = $row['Id'] ?? null;
                $sql = $row['Info'] ?? null;
                if (is_scalar($id) && (string) $id === $connectionId && is_string($sql)
                    && str_contains($sql, "`$table`") && str_ends_with($sql, 'FOR UPDATE')) {
                    return;
                }
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        self::fail('The worker never reached its locking read while the competing write was held.');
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
