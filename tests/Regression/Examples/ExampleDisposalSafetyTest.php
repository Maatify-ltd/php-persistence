<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression\Examples;

use Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\HostRaisedPdoException;
use Maatify\PhpPersistence\Tests\Unit\Transaction\Repository\RootFixtureCleanupObserver;
use Maatify\PhpPersistence\Transaction\Enum\ProtectedTransactionDispositionEnum as Disposition;
use PHPUnit\Framework\TestCase;
use Closure;
use DomainException;
use PDO;
use PDOException;
use PDOStatement;
use LogicException;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__, 3) . '/examples/_bootstrap.php';

/**
 * The disposal pattern the examples and the Usage Guide teach, without a database. The behavioral tests prove the failure
 * precedence and the receipt-based decision of the shared helpers; the structural tests only check that no example or guide
 * snippet hands a connection back or discards it bare.
 */
final class ExampleDisposalSafetyTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    /** @var list<string> */
    private array $reported = [];

    private function report(): Closure
    {
        $this->reported = [];

        return function (string $message): void {
            $this->reported[] = $message;
        };
    }

    public function testOnlyAConfirmedEndLetsTheHostTakeTheConnectionBack(): void
    {
        self::assertSame('return', php_persistence_example_checkout_action(Disposition::Reusable));
        self::assertSame('return', php_persistence_example_checkout_action(Disposition::Unchanged));
        self::assertSame('discard', php_persistence_example_checkout_action(Disposition::DiscardRequired));
        self::assertSame('discard', php_persistence_example_checkout_action(null), 'No receipt is not a confirmed end.');
    }

    public function testDisposalFollowsTheReceiptAndTouchesTheConnectionOnce(): void
    {
        foreach ([[Disposition::Reusable, 'back'], [Disposition::Unchanged, 'back'], [Disposition::DiscardRequired, 'discard']] as [$disposition, $expected]) {
            $calls = [];
            php_persistence_example_dispose(
                $disposition,
                null,
                static function () use (&$calls): void {
                    $calls[] = 'back';
                },
                static function () use (&$calls): void {
                    $calls[] = 'discard';
                },
                $this->report(),
            );

            self::assertSame([$expected], $calls);
            self::assertSame([], $this->reported);
        }
    }

    public function testAFailedHandoffWithAFirstFailureIsReportedAndNeverReplacesIt(): void
    {
        $primary = new RuntimeException('first');

        foreach ([Disposition::Reusable, Disposition::DiscardRequired, null] as $disposition) {
            $this->reported = [];
            php_persistence_example_dispose(
                $disposition,
                $primary,
                static fn(): never => throw new LogicException('take back failed'),
                static fn(): never => throw new LogicException('discard failed'),
                $this->report(),
            );

            self::assertCount(1, $this->reported, 'The secondary failure is reported, not thrown.');
            self::assertStringContainsString('failed', implode(' ', $this->reported));
        }
    }

    public function testAFailedHandoffWithoutAFirstFailureIsTheFailure(): void
    {
        $failure = new LogicException('take back failed');

        try {
            php_persistence_example_dispose(Disposition::Reusable, null, static fn(): never => throw $failure, static fn(): null => null, $this->report());
            self::fail('The failed handoff must be thrown.');
        } catch (LogicException $thrown) {
            self::assertSame($failure, $thrown);
        }
    }

    public function testNoReceiptWithoutAFirstFailureDiscardsAndFailsInsteadOfPassingAsSuccess(): void
    {
        $calls = [];

        try {
            php_persistence_example_dispose(
                null,
                null,
                static function () use (&$calls): void {
                    $calls[] = 'back';
                },
                static function () use (&$calls): void {
                    $calls[] = 'discard';
                },
                $this->report(),
            );
            self::fail('A checkout without a confirmed end must not end green.');
        } catch (RuntimeException $thrown) {
            self::assertStringContainsString('without a confirmed outcome', $thrown->getMessage());
        }

        self::assertSame(['discard'], $calls, 'It is discarded, never returned.');
    }

    public function testNoReceiptWithAFirstFailureIsDiscardedAndTheFirstFailureStaysTheOnlyOne(): void
    {
        $calls = [];
        php_persistence_example_dispose(
            null,
            new RuntimeException('first'),
            static function () use (&$calls): void {
                $calls[] = 'back';
            },
            static function () use (&$calls): void {
                $calls[] = 'discard';
            },
            $this->report(),
        );

        self::assertSame(['discard'], $calls);
        self::assertSame([], $this->reported);
    }

    public function testAFixtureCleanupFailureNeverReplacesTheFailureInFlight(): void
    {
        foreach ([static fn(): never => throw new RuntimeException('cleanup'), static fn(): false => false] as $cleanup) {
            $ran = false;
            php_persistence_example_drop_fixture(static function () use ($cleanup, &$ran): mixed {
                $ran = true;

                return $cleanup();
            }, new RuntimeException('first'));

            self::assertTrue($ran, 'The cleanup was attempted and its failure did not escape.');
        }
    }

    /** The Throwable an invocation raised, captured here so every assertion runs outside the catch region. */
    private static function raised(Closure $invocation): ?Throwable
    {
        try {
            $invocation();
        } catch (Throwable $thrown) {
            return $thrown;
        }

        return null;
    }

    public function testAFixtureCleanupThatThrowsWithoutAFailureInFlightFailsWithThatExactThrowable(): void
    {
        $failure = new RuntimeException('cleanup');

        $thrown = self::raised(static fn() => php_persistence_example_drop_fixture(static fn(): never => throw $failure, null));

        self::assertSame($failure, $thrown, 'A normal return would have hidden the cleanup failure.');
    }

    public function testAFixtureCleanupThatReturnsFalseWithoutAFailureInFlightFailsAsNotAcknowledged(): void
    {
        $thrown = self::raised(static fn() => php_persistence_example_drop_fixture(static fn(): false => false, null));

        self::assertInstanceOf(RuntimeException::class, $thrown, 'A normal return would have hidden the unacknowledged cleanup.');
        self::assertSame('The fixture cleanup was not acknowledged.', $thrown->getMessage());
    }

    public function testACleanupThatSucceedsNeverThrows(): void
    {
        foreach ([null, new RuntimeException('first')] as $inFlight) {
            self::assertNull(self::raised(static fn() => php_persistence_example_drop_fixture(static fn(): int => 0, $inFlight)));
        }
    }

    /** EX-03: a normal return is a legitimate fixture failure, an expected Throwable is handed back, anything else escapes as the same object. */
    public function testAnExpectedFailureIsReturnedAnUnexpectedOneEscapesUnchangedAndNoFailureIsAFixtureAssertion(): void
    {
        $expected = new LogicException('expected');
        $returned = php_persistence_example_expect_failure(static fn(): never => throw $expected, static fn(Throwable $failure): bool => $failure === $expected, 'did not occur');
        self::assertSame($expected, $returned);

        $unexpected = new DomainException('unexpected');
        $thrown = self::raised(static fn() => php_persistence_example_expect_failure(static fn(): never => throw $unexpected, static fn(Throwable $failure): bool => $failure instanceof RuntimeException, 'did not occur'));
        self::assertSame($unexpected, $thrown, 'The unexpected failure is the very object that escapes, never an assertion or a wrapper.');

        $missing = self::raised(static fn() => php_persistence_example_expect_failure(static fn(): int => 1, static fn(Throwable $failure): bool => true, 'the expected failure did not occur'));
        self::assertInstanceOf(RuntimeException::class, $missing);
        self::assertSame('the expected failure did not occur', $missing->getMessage());
    }

    /**
     * F147-02: classification is best effort. A predicate that cannot establish the expected failure (it answers anything but
     * `true`, or it throws, for example on an unreadable diagnostic accessor) never replaces the original Throwable.
     */
    public function testClassificationThatCannotEstablishTheExpectedFailureNeverReplacesTheOriginal(): void
    {
        $unreadable = new HostRaisedPdoException('original driver failure');
        $thrown = self::raised(static fn() => php_persistence_example_expect_failure(
            static fn(): never => throw $unreadable,
            static fn(Throwable $failure): bool => $failure instanceof PDOException && ($failure->errorInfo[1] ?? null) === 1062,
            'did not occur',
        ));
        self::assertSame($unreadable, $thrown, 'The unreadable diagnostic cannot replace the original failure.');
        self::assertGreaterThan(0, $unreadable->accessorReads, 'The classification really reached the throwing accessor.');

        $samePrimary = new PDOException('another duplicate-shaped failure');
        $samePrimary->errorInfo = ['23000', 1062, 'dup'];
        foreach ([
            'the evidence is not established' => static fn(Throwable $failure): bool => false,
            'another object than the proven one' => static fn(Throwable $failure): bool => $failure === new PDOException('other'),
        ] as $label => $predicate) {
            $thrown = self::raised(static fn() => php_persistence_example_expect_failure(static fn(): never => throw $samePrimary, $predicate, 'did not occur'));
            self::assertSame($samePrimary, $thrown, $label . ': a same-type failure that is not proven expected escapes unchanged.');
        }

        $consumed = php_persistence_example_expect_failure(static fn(): never => throw $samePrimary, static fn(Throwable $failure): bool => $failure === $samePrimary, 'did not occur');
        self::assertSame($samePrimary, $consumed, 'A failure proven expected is returned.');
    }

    /**
     * F147-02: an expected failure is accepted only after its own receipt and recovery facts are proven. A proof that is
     * false, not exactly true, or unreadable leaves the original Throwable escaping as the same object.
     */
    public function testAnExpectedFailureIsAcceptedOnlyAfterItsProofAndOtherwiseTheOriginalEscapes(): void
    {
        $original = new LogicException('original');

        self::assertNull(self::raised(static fn() => php_persistence_example_accept_proven_failure($original, static fn(): bool => true)));

        $unproven = self::raised(static fn() => php_persistence_example_accept_proven_failure($original, static fn(): bool => false));
        self::assertSame($original, $unproven, 'An unconfirmed receipt or recovery leaves the original failure.');

        $unreadable = self::raised(static fn() => php_persistence_example_accept_proven_failure($original, static fn(): bool => throw new RuntimeException('proof read failed')));
        self::assertSame($original, $unreadable, 'A failed proof read never replaces the original failure.');
    }

    /**
     * @param (Closure(string): (int|false))|null $onExec
     * @return PDO&object{calls: list<string>, statements: list<string>}
     */
    private static function scriptedConnection(bool $inTransaction = false, ?Closure $onExec = null): PDO
    {
        return new class ($inTransaction, $onExec) extends PDO {
            /** @var list<string> */
            public array $calls = [];

            /** @var list<string> */
            public array $statements = [];

            /** @param (Closure(string): (int|false))|null $onExec */
            public function __construct(private readonly bool $active, private readonly ?Closure $onExec) {}

            public function inTransaction(): bool
            {
                $this->calls[] = 'inTransaction';

                return $this->active;
            }

            public function exec(string $statement): int|false
            {
                $this->calls[] = 'exec';
                $this->statements[] = $statement;

                return $this->onExec === null ? 0 : ($this->onExec)($statement);
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): never
            {
                $this->calls[] = 'query';

                throw new LogicException('No SQL may be sent on a suspect connection.');
            }
        };
    }

    /**
     * F147-02 residual: the fixture's setup stops at its own boundary. An unacknowledged or throwing KILL is its own fixture
     * failure: no post-setup work runs, no second KILL is sent, and a thrown Throwable keeps its identity. The acknowledged
     * loss is sent once and still lets the post-setup work run.
     */
    public function testAnUnacknowledgedOrThrowingLossSetupStopsAtItsOwnBoundary(): void
    {
        $setupFailure = new RuntimeException('KILL transport failed');
        foreach ([
            'not acknowledged' => [static fn(string $statement) => false, null],
            'throws' => [static fn(string $statement): never => throw $setupFailure, $setupFailure],
        ] as $label => [$onExec, $expected]) {
            $admin = self::scriptedConnection(false, $onExec);
            $loss = ['acknowledged' => false, 'failure' => null];
            $afterSetup = 0;
            $callback = static function () use ($admin, &$loss, &$afterSetup): void {
                php_persistence_example_simulate_session_loss($admin, '9223372036854775808', $loss);
                ++$afterSetup;
            };

            $first = self::raised($callback);
            $second = self::raised($callback);

            self::assertInstanceOf(RuntimeException::class, $first, $label);
            self::assertSame($first, $second, $label . ': the repeated dispatch rethrows the recorded failure.');
            if ($expected !== null) {
                self::assertSame($expected, $first, $label . ': a thrown setup Throwable keeps its identity.');
            }
            self::assertSame(['KILL CONNECTION 9223372036854775808'], $admin->statements, $label . ': the setup is never dispatched twice.');
            self::assertSame(0, $afterSetup, $label . ': no post-setup work follows an unacknowledged setup.');
            self::assertFalse($loss['acknowledged'], $label);
            self::assertSame($first, $loss['failure'], $label);
        }

        $admin = self::scriptedConnection(false, static fn(string $statement) => 0);
        $loss = ['acknowledged' => false, 'failure' => null];
        $afterSetup = 0;
        foreach ([1, 2] as $invocation) {
            php_persistence_example_simulate_session_loss($admin, '42', $loss);
            ++$afterSetup;
        }
        self::assertSame(['KILL CONNECTION 42'], $admin->statements, 'An acknowledged loss is sent once.');
        self::assertSame(2, $afterSetup);
        self::assertTrue($loss['acknowledged']);
        self::assertNull($loss['failure']);
    }

    /**
     * F147-03 residual: the raw runner example's rollback proof. The suspect connection is only observed locally, the
     * independent connection must read exactly the expected count, and any refusal or unreadable proof leaves the exact
     * callback exception escaping.
     */
    public function testTheRawRunnerRollbackIsAcceptedOnlyAfterAnIdleObservationAndAnIndependentCount(): void
    {
        $original = new RuntimeException('simulated failure after an uncommitted insert');
        $accept = static function (PDO $suspect, RootFixtureCleanupObserver $independent) use ($original): void {
            php_persistence_example_accept_proven_failure($original, static fn(): bool => php_persistence_example_raw_rollback_proven($suspect, $independent, '`invoices`', 1));
        };

        $suspect = self::scriptedConnection();
        $independent = new RootFixtureCleanupObserver(['1']);
        self::assertNull(self::raised(static fn() => $accept($suspect, $independent)), 'A healthy proof consumes the expected failure.');
        self::assertSame(['inTransaction'], $suspect->calls, 'Only a local state check runs on the suspect connection.');
        self::assertSame(['SELECT COUNT(*) FROM `invoices`'], $independent->queries);

        foreach ([[1, true], '1'] as $exact) {
            self::assertNull(self::raised(static fn() => $accept(self::scriptedConnection(), new RootFixtureCleanupObserver([$exact]))), 'The native integer and its exact decimal string are both accepted.');
        }

        $unresolved = self::scriptedConnection(true);
        $untouched = new RootFixtureCleanupObserver(['1']);
        self::assertSame($original, self::raised(static fn() => $accept($unresolved, $untouched)), 'An unresolved transaction leaves the original failure.');
        self::assertSame(['inTransaction'], $unresolved->calls, 'No SQL is sent on an unresolved suspect connection.');
        self::assertSame([], $untouched->queries, 'No proof is read once the connection is not idle.');

        foreach ([
            'a wrong count' => ['2'],
            'a refused query' => [false],
            'a throwing query' => [new RuntimeException('observer failed')],
            'a non-canonical count' => ['x'],
            'a trailing garbage count that casts to the expected one' => ['1x'],
            'a fractional string that casts to the expected one' => ['1.5'],
            'a float that casts to the expected one' => [[1.5, true]],
            'an exponent string' => ['1e0'],
            'a leading zero' => ['01'],
            'a padded count' => [' 1'],
            'a count beyond the integer range' => ['9223372036854775808'],
            'an unacknowledged cursor release' => [['1', false]],
            'a cursor release that throws' => [['1', new RuntimeException('close failed')]],
        ] as $label => $reads) {
            $suspect = self::scriptedConnection();
            $thrown = self::raised(static fn() => $accept($suspect, new RootFixtureCleanupObserver($reads)));
            self::assertSame($original, $thrown, $label . ': the original callback exception escapes.');
            self::assertSame(['inTransaction'], $suspect->calls, $label);
        }
    }

    /** @return iterable<string, array{mixed, int|null}> */
    public static function exactIntegerObservations(): iterable
    {
        yield 'a native int' => [7, 7];
        yield 'zero' => ['0', 0];
        yield 'an exact decimal' => ['1999', 1999];
        yield 'a negative decimal' => ['-5', -5];
        yield 'the largest int' => [(string) PHP_INT_MAX, PHP_INT_MAX];
        yield 'one beyond the largest int' => ['9223372036854775808', null];
        yield 'trailing garbage' => ['1x', null];
        yield 'a fraction' => ['1.5', null];
        yield 'a float' => [1.0, null];
        yield 'an exponent' => ['1e3', null];
        yield 'a leading zero' => ['01', null];
        yield 'a plus sign' => ['+1', null];
        yield 'negative zero' => ['-0', null];
        yield 'padding' => [' 1', null];
        yield 'the empty string' => ['', null];
        yield 'false' => [false, null];
        yield 'null' => [null, null];
    }

    /** F147-03 residual: the proof's integer observation is exact; only an int or its canonical decimal in range is accepted. */
    #[\PHPUnit\Framework\Attributes\DataProvider('exactIntegerObservations')]
    public function testAnIntegerObservationIsExactAndNeverCastIntoAMatch(mixed $value, ?int $expected): void
    {
        $result = null;
        $failure = self::raised(static function () use ($value, &$result): void {
            $result = php_persistence_example_exact_int($value);
        });

        if ($expected === null) {
            self::assertInstanceOf(RuntimeException::class, $failure);
            self::assertNull($result);
        } else {
            self::assertNull($failure);
            self::assertSame($expected, $result);
        }
    }

    /**
     * @param list<mixed> $rows
     * @return PDO&object{calls: list<string>}
     */
    private static function totalsConnection(array $rows, bool|RuntimeException $closeResult = true): PDO
    {
        return new class ($rows, $closeResult) extends PDO {
            /** @var list<string> */
            public array $calls = [];

            /** @param list<mixed> $rows */
            public function __construct(private readonly array $rows, private readonly bool|RuntimeException $closeResult) {}

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement
            {
                $this->calls[] = 'query';

                return new class ($this->rows, $this->closeResult) extends PDOStatement {
                    /** @param list<mixed> $rows */
                    public function __construct(private readonly array $rows, private readonly bool|RuntimeException $closeResult) {}

                    /** @return list<mixed> */
                    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                    {
                        return $this->rows;
                    }

                    public function closeCursor(): bool
                    {
                        if ($this->closeResult instanceof RuntimeException) {
                            throw $this->closeResult;
                        }

                        return $this->closeResult;
                    }
                };
            }
        };
    }

    /** F147-03 residual: the local totals path itself converts exactly, so a lossy value can never equal the expected list. */
    public function testTheLocalTotalsReadIsExactAndAcknowledgesItsCursor(): void
    {
        self::assertSame([1999, 2500], php_persistence_example_read_totals(self::totalsConnection(['1999', 2500]), '`invoices`'));

        foreach ([
            'trailing garbage' => [['1999', '2500x']],
            'a fraction' => [['1999', '2500.5']],
            'a float' => [['1999', 2500.0]],
            'an out of range total' => [['1999', '9223372036854775808']],
            'an unacknowledged cursor release' => [['1999', '2500'], false],
            'a cursor release that throws' => [['1999', '2500'], new RuntimeException('close failed')],
        ] as $label => $arguments) {
            $thrown = self::raised(static fn() => php_persistence_example_read_totals(self::totalsConnection(...$arguments), '`invoices`'));
            self::assertInstanceOf(RuntimeException::class, $thrown, $label);
        }

        $original = new RuntimeException('simulated failure after a savepoint-local insert');
        foreach ([['1999', '2500x'], ['1999', '2500.5'], [1999, 2500.0]] as $rows) {
            $caller = self::scriptedConnection(true);
            $thrown = self::raised(static fn() => php_persistence_example_accept_proven_failure($original, static fn(): bool => php_persistence_example_local_undo_proven(
                $caller,
                static fn(PDO $connection): array => php_persistence_example_read_totals(self::totalsConnection($rows), '`invoices`'),
                [1999, 2500],
            )));
            self::assertSame($original, $thrown, 'A lossy total never proves the local undo; the original failure escapes.');
        }
    }

    /** F147-03 residual: the caller-owned example accepts a failed callback only while the caller transaction is active and the totals are exactly the expected ones. */
    public function testTheCallerOwnedUndoIsAcceptedOnlyWhileItsTransactionAndTotalsAreProven(): void
    {
        $original = new RuntimeException('simulated failure after a savepoint-local insert');
        $reads = 0;
        $accept = static function (PDO $caller, Closure $readTotals) use ($original): void {
            php_persistence_example_accept_proven_failure($original, static fn(): bool => php_persistence_example_local_undo_proven($caller, $readTotals, [1999, 2500]));
        };
        $totals = static function (array $rows) use (&$reads): Closure {
            return static function (PDO $connection) use ($rows, &$reads): array {
                ++$reads;

                return $rows;
            };
        };

        self::assertNull(self::raised(static fn() => $accept(self::scriptedConnection(true), $totals([1999, 2500]))), 'A proven local undo is accepted.');
        self::assertSame(1, $reads);

        $reads = 0;
        $idle = self::scriptedConnection(false);
        self::assertSame($original, self::raised(static fn() => $accept($idle, $totals([1999, 2500]))), 'A caller transaction that is no longer active is refused.');
        self::assertSame(0, $reads, 'No totals are read once the transaction is not active.');
        self::assertSame(['inTransaction'], $idle->calls);

        self::assertSame($original, self::raised(static fn() => $accept(self::scriptedConnection(true), $totals([1999, 2500, 300]))), 'The callback write was not undone.');
        self::assertSame($original, self::raised(static fn() => $accept(self::scriptedConnection(true), $totals([1999]))), 'The caller\'s own earlier write is missing.');
        self::assertSame($original, self::raised(static fn() => $accept(self::scriptedConnection(true), static fn(PDO $connection): never => throw new RuntimeException('totals unreadable'))), 'An unreadable observation never replaces the original failure.');
    }

    /**
     * Lines of the handoff calls that no `try` block and no call to the shared disposal helper encloses. This is only a
     * structural check that a handoff is never left bare: the failure precedence itself is proved by the behavioral tests above.
     *
     * @return list<int>
     */
    private static function unguardedHandoffs(string $php): array
    {
        $tokens = token_get_all("<?php\n" . $php);
        $stack = [];
        $unguarded = [];
        $previous = null;
        foreach ($tokens as $index => $token) {
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $stack[] = $previous !== null && is_array($previous) && $previous[0] === T_TRY ? 'try' : 'other';
            } elseif ($token === '(') {
                $stack[] = is_array($previous) && $previous[0] === T_STRING && $previous[1] === 'php_persistence_example_dispose' ? 'dispose' : 'other';
            } elseif ($token === '}' || $token === ')') {
                array_pop($stack);
            } elseif (is_array($token) && $token[0] === T_STRING && in_array($token[1], ['returnForHost', 'discardForHost'], true)) {
                $before = $tokens[$index - 1] ?? null;
                if (is_array($before) && $before[0] === T_OBJECT_OPERATOR && !in_array('try', $stack, true) && !in_array('dispose', $stack, true)) {
                    $unguarded[] = $token[2] - 1;
                }
            }
            if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $previous = $token;
            }
        }

        return $unguarded;
    }

    public function testTheScannerRejectsABareHandoffAndAcceptsAGuardedOne(): void
    {
        $bare = "try { work(); } finally {\n    \$checkout->returnForHost();\n}";
        $guarded = "try { work(); } finally {\n    try {\n        \$checkout->discardForHost();\n    } catch (Throwable \$secondary) {\n    }\n}";
        $shared = "php_persistence_example_dispose(\$d, \$p, static fn() => \$checkout->returnForHost(), static fn() => \$checkout->discardForHost());";

        self::assertSame([2], self::unguardedHandoffs($bare));
        self::assertSame([], self::unguardedHandoffs($guarded));
        self::assertSame([], self::unguardedHandoffs($shared));
    }

    public function testNoExampleHandsAConnectionBackOrDiscardsItOutsideAGuard(): void
    {
        $files = glob(self::ROOT . '/examples/*.php');
        self::assertNotFalse($files);
        self::assertNotSame([], $files);
        foreach ($files as $file) {
            $source = file_get_contents($file);
            self::assertNotFalse($source);
            self::assertSame([], self::unguardedHandoffs($source), basename($file) . ' hands a connection back or discards it without a guard.');
        }
    }

    public function testNoUsageGuideSnippetHandsAConnectionBackOrDiscardsItOutsideAGuard(): void
    {
        $guide = file_get_contents(self::ROOT . '/docs/guides/USAGE_GUIDE.md');
        self::assertNotFalse($guide);
        self::assertGreaterThan(0, preg_match_all('/```php\n(.*?)\n```/s', $guide, $blocks));
        foreach ($blocks[1] as $snippet) {
            self::assertSame([], self::unguardedHandoffs($snippet), 'A Usage Guide snippet hands a connection back or discards it without a guard.');
        }
    }
}
