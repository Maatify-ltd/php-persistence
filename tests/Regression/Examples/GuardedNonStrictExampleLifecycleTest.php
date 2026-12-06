<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression\Examples;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__, 3) . '/examples/_bootstrap.php';

/** Executes the example's own setup/finally code with test-owned PDOs; adds no example/runtime test seam. */
final class GuardedNonStrictExampleLifecycleTest extends TestCase
{
    /** @return iterable<string, array{bool, string}> */
    public static function setupFailures(): iterable
    {
        yield 'CREATE failure never owns a table' => [true, 'ack'];
        yield 'INSERT failure after CREATE' => [false, 'ack'];
        yield 'cleanup false preserves setup failure' => [false, 'false'];
        yield 'cleanup Throwable preserves setup failure' => [false, 'throw'];
    }

    #[DataProvider('setupFailures')]
    public function testActualSetupFailureRetiresAliasAndDropsOnlyItsCreatedFixture(bool $failCreate, string $cleanup): void
    {
        $primary = new RuntimeException('setup failed');
        $observer = $this->observer($primary, $failCreate, $cleanup);
        [$escaped, $aliasPresent] = $this->runExampleTail($observer);

        self::assertSame($primary, $escaped);
        self::assertFalse($aliasPresent, 'The example removes its Host PDO alias before fixture cleanup.');
        self::assertSame($failCreate ? ['CREATE'] : ['CREATE', 'INSERT', 'DROP'], $observer->calls);
    }

    public function testActualCleanupRejectsFalseWithoutAPrimaryFailure(): void
    {
        $observer = $this->observer(new RuntimeException('unused'), false, 'false');
        [$escaped, $aliasPresent] = $this->runExampleTail($observer, cleanupOnly: true);

        self::assertInstanceOf(RuntimeException::class, $escaped);
        self::assertSame('The fixture cleanup was not acknowledged.', $escaped->getMessage());
        self::assertFalse($aliasPresent);
        self::assertSame(['DROP'], $observer->calls);
    }

    public function testActualCleanupDoesNotDropAnUnownedFixture(): void
    {
        $observer = $this->observer(new RuntimeException('unused'), false, 'ack');
        [$escaped, $aliasPresent] = $this->runExampleTail($observer, cleanupOnly: true, created: false);

        self::assertNull($escaped);
        self::assertFalse($aliasPresent);
        self::assertSame([], $observer->calls);
    }

    /**
     * Only the external connection bootstrap is replaced. Setup failures execute the actual remaining example;
     * cleanup-only controls execute its final finally body, delegating to the real shared cleanup helper.
     *
     * @return array{?Throwable, bool}
     */
    private function runExampleTail(PDO $observer, bool $cleanupOnly = false, bool $created = true): array
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/examples/guarded_non_strict_matched_identity_usage.php');
        self::assertIsString($source);
        $boundary = '$observer = php_persistence_example_connect();';
        $start = strpos($source, $boundary);
        self::assertNotFalse($start);
        $code = substr($source, $start + strlen($boundary));
        if ($cleanupOnly) {
            $boundary = '} finally {';
            $start = strrpos($source, $boundary);
            $end = strrpos($source, '}');
            self::assertNotFalse($start);
            self::assertNotFalse($end);
            $code = substr($source, $start + strlen($boundary), $end - $start - strlen($boundary));
        }
        $table = 'owned_fixture';
        $failure = null;
        $pdo = new class extends PDO {
            public function __construct() {}
        };
        $escaped = null;
        try {
            eval($code);
        } catch (Throwable $caught) {
            $escaped = $caught;
        }
        $aliasPresent = eval('return isset($pdo);');
        self::assertIsBool($aliasPresent);

        return [$escaped, $aliasPresent];
    }

    /** @return PDO&object{calls: list<string>} */
    private function observer(Throwable $primary, bool $failCreate, string $cleanup): PDO
    {
        return new class ($primary, $failCreate, $cleanup) extends PDO {
            /** @var list<string> */
            public array $calls = [];

            public function __construct(private readonly Throwable $primary, private readonly bool $failCreate, private readonly string $cleanup) {}

            public function exec(string $statement): int|false
            {
                $verb = explode(' ', $statement, 2)[0];
                $this->calls[] = $verb;
                if (($verb === 'CREATE' && $this->failCreate) || $verb === 'INSERT') {
                    throw $this->primary;
                }
                if ($verb === 'DROP') {
                    return match ($this->cleanup) {
                        'false' => false,
                        'throw' => throw new RuntimeException('cleanup failed'),
                        default => 0,
                    };
                }

                return 0;
            }
        };
    }
}
