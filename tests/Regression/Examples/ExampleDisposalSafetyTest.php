<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression\Examples;

use Maatify\PhpPersistence\Transaction\Enum\ProtectedTransactionDispositionEnum as Disposition;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 3) . '/examples/_bootstrap.php';

/**
 * The disposal pattern the examples and the Usage Guide teach, without a database: the Host takes a protected
 * checkout back only from a confirmed end, a failure while handing it back or discarding it never replaces the
 * first failure, and no example or guide snippet hands a connection back or discards it outside a guard.
 */
final class ExampleDisposalSafetyTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    public function testOnlyAConfirmedEndLetsTheHostTakeTheConnectionBack(): void
    {
        self::assertSame('return', php_persistence_example_checkout_action(Disposition::Reusable, false));
        self::assertSame('return', php_persistence_example_checkout_action(Disposition::Unchanged, false));
        self::assertSame('discard', php_persistence_example_checkout_action(Disposition::DiscardRequired, false));
        self::assertSame('discard', php_persistence_example_checkout_action(Disposition::DiscardRequired, true));
        self::assertSame('discard', php_persistence_example_checkout_action(null, true), 'A failure with no confirmed end is discarded.');
        self::assertSame('return', php_persistence_example_checkout_action(null, false));
    }

    public function testACleanupFailureNeverReplacesTheFailureInFlight(): void
    {
        $ran = 0;
        $inFlight = new RuntimeException('first');
        php_persistence_example_drop_fixture(static function () use (&$ran): never {
            ++$ran;

            throw new RuntimeException('cleanup');
        }, $inFlight);

        self::assertSame(1, $ran, 'The cleanup was attempted and its failure did not escape.');
    }

    public function testACleanupFailureWithoutAFailureInFlightFailsTheExample(): void
    {
        $this->expectExceptionObject(new RuntimeException('cleanup'));

        php_persistence_example_drop_fixture(static fn(): never => throw new RuntimeException('cleanup'), null);
    }

    /**
     * Lines of the handoff calls that no `try` block encloses. A `finally` or any other plain block does not guard a
     * call that can throw: its failure would replace the exception that is already propagating.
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
            } elseif ($token === '}') {
                array_pop($stack);
            } elseif (is_array($token) && $token[0] === T_STRING && in_array($token[1], ['returnForHost', 'discardForHost'], true)) {
                $before = $tokens[$index - 1] ?? null;
                if (is_array($before) && $before[0] === T_OBJECT_OPERATOR && !in_array('try', $stack, true)) {
                    $unguarded[] = $token[2] - 1;
                }
            }
            if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $previous = $token;
            }
        }

        return $unguarded;
    }

    public function testTheScannerRejectsAHandoffInAPlainFinallyAndAcceptsAGuardedOne(): void
    {
        $bare = "try { work(); } finally {\n    \$checkout->returnForHost();\n}";
        $guarded = "try { work(); } finally {\n    try {\n        \$checkout->discardForHost();\n    } catch (Throwable \$secondary) {\n    }\n}";

        self::assertSame([2], self::unguardedHandoffs($bare));
        self::assertSame([], self::unguardedHandoffs($guarded));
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
