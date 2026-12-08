<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum as Outcome;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;

require __DIR__ . '/vendor/autoload.php';

/*
 * Installed consumer scenario of the resource scopes (#132 S1-U4): scope(), hostWork() and stopAfterCompositeFailure()
 * through production Composer autoloading. The named lock is a consumer-shaped trusted Host resource; GET_LOCK and
 * RELEASE_LOCK are sent only by this harness's own trusted callbacks, never by the library.
 */

function scopeEnvironment(string $name): string
{
    $value = getenv('PHP_PERSISTENCE_IT_' . $name);
    if (!is_string($value) || $value === '') {
        throw new RuntimeException('Missing consumer database field: ' . $name);
    }

    return $value;
}

function scopeConnection(): PDO
{
    return new PDO(
        'mysql:host=' . scopeEnvironment('HOST') . ';port=' . scopeEnvironment('PORT') . ';dbname=' . scopeEnvironment('DATABASE') . ';charset=utf8mb4',
        scopeEnvironment('USER'),
        scopeEnvironment('PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false],
    );
}

function scopeAssert(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

function scopeValue(PDO $pdo, string $sql): string
{
    $statement = $pdo->query($sql);
    if (!$statement instanceof PDOStatement) {
        throw new RuntimeException('Cannot execute a consumer fixture read.');
    }
    $value = $statement->fetchColumn();
    scopeAssert($statement->closeCursor() && (is_string($value) || is_int($value)), 'Cannot read a consumer fixture value');

    return (string) $value;
}

/** The trusted lock call: an affirmative result and a confirmed cursor close, or a genuine throw. */
function scopeLock(PDO $raw, string $sql): void
{
    $statement = $raw->query($sql);
    if (!$statement instanceof PDOStatement) {
        throw new RuntimeException('The lock call was not acknowledged.');
    }
    $result = $statement->fetchColumn();
    if ($statement->closeCursor() !== true || (string) $result !== '1') {
        throw new RuntimeException('The lock call was not affirmative.');
    }
}

/** Whether the observer positively reads that the session ended. */
function scopeSessionEnded(PDO $observer, string $session): bool
{
    for ($attempt = 0; $attempt < 30; ++$attempt) {
        gc_collect_cycles();
        try {
            if (scopeValue($observer, 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ' . $session) === '0') {
                return true;
            }
        } catch (Throwable) {
            return false;
        }
        usleep(100_000);
    }

    return false;
}

$reflection = new ReflectionClass(Owner::class);
$signature = static fn(string $name): string => preg_replace('/\s+/', ' ', implode(', ', array_map(
    static fn(ReflectionParameter $parameter): string => ($parameter->getType() ?? '') . ' $' . $parameter->getName() . ($parameter->isDefaultValueAvailable() ? ' = ' . var_export($parameter->getDefaultValue(), true) : ''),
    $reflection->getMethod($name)->getParameters(),
))) . ': ' . $reflection->getMethod($name)->getReturnType();
scopeAssert($reflection->isFinal(), 'The owner stays final');
scopeAssert($signature('scope') === 'callable $work: mixed', 'Unexpected installed scope signature');
scopeAssert($signature('hostWork') === 'callable $work: mixed', 'Unexpected installed hostWork signature');
scopeAssert($signature('stopAfterCompositeFailure') === 'Throwable $first, ?callable $cleanup = NULL: void', 'Unexpected installed stopAfterCompositeFailure signature');

$schema = scopeEnvironment('DATABASE');
$observer = scopeConnection();
$table = 'consumer_scope_' . bin2hex(random_bytes(5));
$lock = 'consumer_lock_' . $table;
$created = $observer->exec("CREATE TABLE $table (id INT PRIMARY KEY, v TINYINT NOT NULL, u INT NOT NULL, UNIQUE KEY uq (u)) ENGINE=InnoDB") !== false;
$sessions = [];
$completed = false;

try {
    $observer->exec("INSERT INTO $table VALUES (1,7,10),(2,7,20)");
    $plan = new SafeMatchedIdentityMutationPlan($schema, $table, ['id' => Domain::integer(0, 999)], ['v', 'u']);
    $lockFree = static fn(): bool => scopeValue($observer, "SELECT IS_FREE_LOCK('$lock')") === '1';

    // Basic: one resource lease around trusted Host work and Owned operations; each true is committed by its own end.
    $pdo = scopeConnection();
    $sessions[] = scopeValue($pdo, 'SELECT CONNECTION_ID()');
    $owner = Owner::strictIdentity($pdo);
    foreach ([static fn() => $owner->hostWork(static fn(): int => 1), static fn() => $owner->stopAfterCompositeFailure(new LogicException('x'))] as $misuse) {
        try {
            $misuse();
            scopeAssert(false, 'A call outside any scope must be refused');
        } catch (TransactionLifecycleException $refusal) {
            scopeAssert($refusal instanceof PhpPersistenceExceptionInterface && !$owner->isStopped(), 'Outside a scope the refusal is a lifecycle refusal and changes nothing');
        }
    }
    $payload = $owner->scope(static function (Owner $context) use ($pdo, $plan, $observer, $table, $lock, $lockFree): string {
        $context->hostWork(static fn(PDO $raw) => scopeLock($raw, "SELECT GET_LOCK('$lock', 0)"));
        scopeAssert(!$lockFree(), 'The trusted lock is held by the scope session');
        scopeAssert($context->newAttempt()->runByIdentity($pdo, $plan, 1, ['v' => 8]), 'The Owned operation matched');
        scopeAssert(scopeValue($observer, "SELECT v FROM $table WHERE id = 1") === '8', 'A Basic true is already committed');
        $context->hostWork(static fn(PDO $raw) => scopeLock($raw, "SELECT RELEASE_LOCK('$lock')"));

        return 'basic';
    });
    scopeAssert($payload === 'basic' && $lockFree() && !$owner->isStopped() && !$pdo->inTransaction(), 'The Basic payload returns after the idle handback');

    // Basic failure: the exact first failure of a qualified operation gets one trusted release, then a sticky stop.
    $first = null;
    $calls = 0;
    $failed = null;
    try {
        $owner->scope(static function (Owner $context) use ($pdo, $plan, $lock, &$first, &$calls, &$failed): void {
            $context->hostWork(static fn(PDO $raw) => scopeLock($raw, "SELECT GET_LOCK('$lock', 0)"));
            $failed = $context->newAttempt();
            try {
                $failed->runByIdentity($pdo, $plan, 2, ['u' => 10]);
            } catch (Throwable $primary) {
                $first = $primary;
                $context->stopAfterCompositeFailure($primary, static function () use ($pdo, $lock, &$calls): void {
                    ++$calls;
                    scopeLock($pdo, "SELECT RELEASE_LOCK('$lock')");
                });

                throw $primary;
            }
        });
        scopeAssert(false, 'The primary must escape');
    } catch (Throwable $escaped) {
        scopeAssert($first !== null && $escaped === $first, 'The exact primary escapes unchanged');
    }
    scopeAssert($failed?->settlement()?->disposition === Disposition::IdleConfirmed, 'The failed operation confirmed its own idle end');
    scopeAssert($calls === 1 && $lockFree() && $owner->isStopped(), 'One cleanup, the lock released, the owner stopped');
    try {
        $owner->scope(static fn(): int => 1);
        scopeAssert(false, 'A stopped owner takes no scope');
    } catch (InvalidTransactionConfigurationException) {
    }

    // Professional: a scope inside a root joins it; the root commits once. hostWork failure: zero cleanup, stop.
    $pro = scopeConnection();
    $sessions[] = scopeValue($pro, 'SELECT CONNECTION_ID()');
    $proOwner = Owner::strictIdentity($pro);
    $root = $proOwner->newTransaction();
    $result = $root->run(static function (Owner $context) use ($pro, $plan, $observer, $table, $lock): bool {
        return $context->scope(static function (Owner $scope) use ($pro, $plan, $observer, $table, $lock): bool {
            $scope->hostWork(static fn(PDO $raw) => scopeLock($raw, "SELECT GET_LOCK('$lock', 0)"));
            $changed = $scope->newAttempt()->runByIdentity($pro, $plan, 2, ['v' => 9]);
            scopeAssert(scopeValue($observer, "SELECT v FROM $table WHERE id = 2") === '7', 'Inside a root a true is pending');
            $scope->hostWork(static fn(PDO $raw) => scopeLock($raw, "SELECT RELEASE_LOCK('$lock')"));

            return $changed;
        });
    });
    scopeAssert($result === true && $root->transactionOutcome() === Outcome::Committed, 'The root committed once');
    scopeAssert(scopeValue($observer, "SELECT v FROM $table WHERE id = 2") === '9' && $lockFree(), 'The joined write is durable and the lock free');

    $calls = 0;
    $hostFailure = null;
    try {
        $proOwner->scope(static function (Owner $context) use ($lock, &$hostFailure, &$calls): void {
            $context->hostWork(static fn(PDO $raw) => scopeLock($raw, "SELECT GET_LOCK('$lock', 0)"));
            try {
                $context->hostWork(static function (): never {
                    throw new DomainException('host work rejected');
                });
            } catch (DomainException $caught) {
                $hostFailure = $caught;
                $context->stopAfterCompositeFailure($caught, static function () use (&$calls): void {
                    ++$calls;
                });

                throw $caught;
            }
        });
    } catch (Throwable $escaped) {
        scopeAssert($hostFailure !== null && $escaped === $hostFailure, 'The exact hostWork failure escapes');
    }
    scopeAssert($calls === 0 && $proOwner->isStopped() && !$lockFree(), 'A hostWork failure is never qualified: zero cleanup, the lock stays with the session');
    $completed = true;
} finally {
    // The fixture is dropped only on a completed run after both Host sessions are proven ended; the original failure is never replaced.
    unset($owner, $proOwner, $root, $failed, $first, $hostFailure, $escaped);
    $pdo = null;
    $pro = null;
    $ended = true;
    foreach ($sessions as $session) {
        $ended = $ended && preg_match('/\A[1-9][0-9]*\z/', $session) === 1 && scopeSessionEnded($observer, $session);
    }
    $dropped = $created && $completed && $ended && $observer->exec("DROP TABLE $table") !== false;
    if (!$dropped) {
        fwrite(STDERR, "Fixture $table left in place; it is left for the disposable cleanup.\n");
    }
}
if (!$dropped) {
    exit(1);
}
echo "Consumer resource scope API verified.\n";
