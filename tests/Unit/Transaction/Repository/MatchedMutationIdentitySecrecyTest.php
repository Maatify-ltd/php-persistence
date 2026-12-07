<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Unit\Transaction\Repository;

use Closure;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan as Plan;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationExecution as Execution;
use Maatify\PhpPersistence\Transaction\Repository\MatchedMutationTarget as Target;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * With exception arguments enabled, the identity and the assigned values of the new path must not appear in the
 * arguments of the frames that carry them. The first Throwable stays the one that is thrown. Only the argument
 * values of the library's own frames are in scope: driver messages and Host frames are not promised.
 */
final class MatchedMutationIdentitySecrecyTest extends TestCase
{
    private const TENANT = '918273645546372819';
    private const CODE = 'SECRET-CODE-9f3a';
    private const TOKEN = 'secret-token-7c1';
    private const EFFECT = 'SECRET-EFFECT-5d2';

    private string $previous = '';

    protected function setUp(): void
    {
        $this->previous = (string) ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', $this->previous);
    }

    private static function plan(): Plan
    {
        return new Plan('fixture', 'rules', [
            'tenant_id' => Domain::integer(0, '18446744073709551615'),
            'code' => Domain::text(),
            'token' => Domain::binary(),
        ], ['effect']);
    }

    /** @return array{tenant_id: string, code: string, token: string} */
    private static function identity(): array
    {
        return ['tenant_id' => self::TENANT, 'code' => self::CODE, 'token' => self::TOKEN];
    }

    /** @return iterable<string, array{Closure(): Throwable}> */
    public static function failures(): iterable
    {
        yield 'an out-of-range integer refused by the plan' => [self::refusedOutOfRange(...)];
        yield 'a non-string text value refused by the plan' => [self::refusedNonString(...)];
        yield 'a locked row that is not the exact identity' => [self::lockedRowMismatch(...)];
        yield 'a read parameter that could not be bound' => [self::readBindFailure(...)];
        yield 'an update parameter that could not be bound' => [self::updateBindFailure(...)];
        yield 'a read parameter whose bind threw' => [self::thrownBind('read')];
        yield 'an update parameter whose bind threw' => [self::thrownBind('update')];
        yield 'an update that was not acknowledged' => [self::unacknowledgedUpdate(...)];
        yield 'guarded non-strict counted diagnostics' => [self::guardedCountFailure(...)];
    }

    private static function refusedOutOfRange(): Throwable
    {
        try {
            self::plan()->normalizeIdentity(['tenant_id' => '99999999999999999999' . self::CODE, 'code' => self::CODE, 'token' => self::TOKEN]);
        } catch (Throwable $failure) {
            return $failure;
        }
        self::fail('The identity must be refused.');
    }

    private static function refusedNonString(): Throwable
    {
        try {
            self::plan()->normalizeIdentity(['tenant_id' => self::TENANT, 'code' => [self::CODE], 'token' => self::TOKEN]);
        } catch (Throwable $failure) {
            return $failure;
        }
        self::fail('The identity must be refused.');
    }

    private static function lockedRowMismatch(): Throwable
    {
        return self::failedExecution(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->rows = [[self::TENANT, self::CODE, 'other-bytes']];
        });
    }

    private static function readBindFailure(): Throwable
    {
        return self::failedExecution(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->faults['bind:read'] = false;
        });
    }

    private static function updateBindFailure(): Throwable
    {
        return self::failedExecution(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->rows = [[self::TENANT, self::CODE, self::TOKEN]];
            $pdo->faults['bind:update'] = false;
        });
    }

    /** @return Closure(): Throwable */
    private static function thrownBind(string $statement): Closure
    {
        return static fn(): Throwable => self::failedExecution(static function (MatchedMutationScriptedPdo $pdo) use ($statement): void {
            $pdo->rows = [[self::TENANT, self::CODE, self::TOKEN]];
            // Created at the failing call, so its trace holds the frames that were on the stack there.
            $pdo->onEvent = static function (string $event) use ($statement): void {
                if ($event === 'bind:' . $statement . ':1') {
                    throw new \PDOException('driver threw while binding');
                }
            };
        });
    }

    private static function guardedCountFailure(): Throwable
    {
        return self::failedExecution(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->sqlMode = '';
            $pdo->rows = [[self::TENANT, self::CODE, self::TOKEN]];
            $pdo->warningRows = [[1]];
        }, true);
    }

    private static function unacknowledgedUpdate(): Throwable
    {
        return self::failedExecution(static function (MatchedMutationScriptedPdo $pdo): void {
            $pdo->rows = [[self::TENANT, self::CODE, self::TOKEN]];
            $pdo->faults['execute:update'] = false;
        });
    }

    /** @param Closure(): Throwable $failing */
    #[DataProvider('failures')]
    public function testNoIdentityOrAssignedValueAppearsInTheArgumentsOfTheFailureTrace(Closure $failing): void
    {
        $failure = $failing();

        // Render only the library's own frames, along the whole chain. Printing an argument shows it verbatim unless
        // it was marked sensitive. The test runner's and the Host's frames are outside this promise.
        $source = dirname(__DIR__, 4) . '/src/';
        $rendered = '';
        for ($link = $failure; $link !== null; $link = $link->getPrevious()) {
            foreach ($link->getTrace() as $frame) {
                // The library's own frames only: the callee frames of the native driver and of the scripted fixture are not.
                $class = $frame['class'] ?? '';
                if (isset($frame['file']) && str_starts_with($frame['file'], $source)
                    && str_starts_with($class, 'Maatify\\PhpPersistence\\') && ! str_starts_with($class, 'Maatify\\PhpPersistence\\Tests\\')
                ) {
                    // Bound closures and the scripted connection print their owner's state, which is not an argument of the library.
                    $rendered .= print_r(array_map(
                        static fn(mixed $argument): mixed => $argument instanceof Closure || $argument instanceof PDO || $argument instanceof PDOStatement ? $argument::class : $argument,
                        $frame['args'] ?? [],
                    ), true);
                }
            }
        }

        self::assertNotSame('', $rendered);
        self::assertStringContainsString('SensitiveParameterValue', $rendered, 'The protected frames are present in the trace.');
        foreach ([self::TENANT, self::CODE, self::TOKEN, self::EFFECT, bin2hex(self::TOKEN)] as $secret) {
            self::assertStringNotContainsString($secret, $rendered);
        }
    }

    /** @param Closure(MatchedMutationScriptedPdo): void $arrange */
    private static function failedExecution(Closure $arrange, bool $guarded = false): Throwable
    {
        $pdo = new MatchedMutationScriptedPdo();
        $arrange($pdo);
        $plan = self::plan();
        $execution = new Execution($pdo);

        try {
            $execution->runTarget(Target::identity($plan, $plan->normalizeIdentity(self::identity())), ['effect' => self::EFFECT], null, $guarded);
        } catch (Throwable $failure) {
            return $failure;
        }
        self::fail('The execution must fail.');
    }
}
