<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as ChildDisposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum as HostAction;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum as Outcome;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationTransaction as Root;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;

require __DIR__ . '/vendor/autoload.php';

function rootEnvironment(string $name): string
{
    $value = getenv('PHP_PERSISTENCE_IT_' . $name);
    if (!is_string($value) || $value === '') {
        throw new RuntimeException('Missing consumer database field: ' . $name);
    }

    return $value;
}

function rootConnection(): PDO
{
    return new PDO(
        'mysql:host=' . rootEnvironment('HOST') . ';port=' . rootEnvironment('PORT') . ';dbname=' . rootEnvironment('DATABASE') . ';charset=utf8mb4',
        rootEnvironment('USER'),
        rootEnvironment('PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5, PDO::ATTR_EMULATE_PREPARES => true, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false],
    );
}

// ROOT-CLEANUP-BEGIN
function rootAssert(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

function rootValue(PDO $pdo, string $sql): string
{
    $statement = $pdo->query($sql);
    if (!$statement instanceof PDOStatement) {
        throw new RuntimeException('Cannot execute a consumer fixture read.');
    }
    $value = $statement->fetchColumn();
    rootAssert($statement->closeCursor() && (is_string($value) || is_int($value)), 'Cannot read a consumer fixture value');

    return (string) $value;
}

/** The exact server session of a connection, read with an acknowledged cursor release. */
function rootSessionId(PDO $pdo): string
{
    $session = rootValue($pdo, 'SELECT CONNECTION_ID()');
    rootAssert(preg_match('/\A[1-9][0-9]*\z/', $session) === 1, 'Invalid consumer fixture session identity');

    return $session;
}

/** Whether the observer positively reads a canonical zero for the session, each read with an acknowledged cursor release. */
function rootSessionEnded(PDO $observer, string $session): bool
{
    if (preg_match('/\A[1-9][0-9]*\z/', $session) !== 1) {
        return false;
    }
    for ($attempt = 0; $attempt < 30; ++$attempt) {
        gc_collect_cycles();
        try {
            $count = rootValue($observer, 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ' . $session);
        } catch (Throwable) {
            return false;
        }
        if (preg_match('/\A(?:0|[1-9][0-9]*)\z/', $count) !== 1) {
            return false;
        }
        if ($count === '0') {
            return true;
        }
        usleep(100_000);
    }

    return false;
}

/**
 * Cleanup of the consumer fixture. It never throws, so it cannot replace a primary failure, and it sends DDL only for a
 * fixture this run created, after a verified completed run with the Host session proven ended and an acknowledged DROP.
 *
 * @return string 'dropped' or the reason the fixture is left to the disposable database
 */
function rootCleanup(PDO $observer, string $table, string $session, bool $created, bool $completed): string
{
    if (!$created) {
        return 'the fixture was not created by this run';
    }
    if (!$completed) {
        return 'the run did not complete';
    }
    try {
        if (!rootSessionEnded($observer, $session)) {
            return 'the Host session is not proven ended';
        }

        return $observer->exec("DROP TABLE $table") === false ? 'the DROP was not acknowledged' : 'dropped';
    } catch (Throwable) {
        return 'the cleanup failed';
    }
}
// ROOT-CLEANUP-END

// The installed public surface: final, privately constructed, not cloneable, exact methods and signatures.
$reflection = new ReflectionClass(Root::class);
rootAssert($reflection->isFinal() && $reflection->getConstructor()?->isPrivate() === true && $reflection->getMethod('__clone')->isPrivate(), 'The root is final, privately constructed and not cloneable');
$methods = array_values(array_filter(array_map(static fn(ReflectionMethod $method): string => $method->getName(), $reflection->getMethods(ReflectionMethod::IS_PUBLIC)), static fn(string $name): bool => !str_starts_with($name, '__')));
sort($methods);
rootAssert($methods === ['failureOf', 'run', 'settlement', 'transactionOutcome'], 'Unexpected installed root methods');
rootAssert((string) (new ReflectionMethod(Owner::class, 'newTransaction'))->getReturnType() === Root::class, 'Unexpected installed newTransaction return type');
rootAssert((string) (new ReflectionMethod(Root::class, 'failureOf'))->getReturnType() === '?' . TransactionAttemptSettlementDTO::class, 'Unexpected installed failureOf return type');

$pdo = rootConnection();
$observer = rootConnection();
$session = rootSessionId($pdo); // Exact session, read under the Host's own authority before any fixture work.
$table = 'consumer_root_' . bin2hex(random_bytes(5));
$schema = rootEnvironment('DATABASE');
$created = $observer->exec("CREATE TABLE $table (id INT PRIMARY KEY, v TINYINT NOT NULL) ENGINE=InnoDB") !== false;
$completed = false;

try {
    $observer->exec("INSERT INTO $table VALUES (1,7),(2,7)");
    $plan = new SafeMatchedIdentityMutationPlan($schema, $table, ['id' => Domain::integer(0, 999)], ['v']);
    $owner = Owner::strictIdentity($pdo);

    // Positive: two children, one commit; the children are pending and the root receipt confirms the commit.
    $root = $owner->newTransaction();
    rootAssert($root->settlement() === null && $root->transactionOutcome() === null, 'A fresh root has no receipt and no outcome');
    $children = [];
    $payload = $root->run(static function (Owner $context) use ($pdo, $plan, $observer, $table, &$children): string {
        foreach ([[1, 8], [2, 9]] as [$id, $value]) {
            $child = $context->newAttempt();
            $children[] = [$child, $child->runByIdentity($pdo, $plan, $id, ['v' => $value])];
        }
        rootAssert(rootValue($observer, "SELECT v FROM $table WHERE id = 1") === '7', 'A child true is pending, not committed');

        return 'done';
    });
    rootAssert($payload === 'done' && $root->transactionOutcome() === Outcome::Committed, 'The payload returns after the confirmed commit');
    rootAssert($root->settlement()?->hostAction === HostAction::None && !$owner->isStopped(), 'The confirmed idle root leaves the owner usable');
    rootAssert($children[0][1] === true && $children[0][0]->settlement()?->disposition === ChildDisposition::HostActiveConfirmed, 'A child receipt stays pending-host history');
    rootAssert(rootValue($observer, "SELECT v FROM $table WHERE id = 1") === '8' && rootValue($observer, "SELECT v FROM $table WHERE id = 2") === '9', 'Both writes are durable');

    // Negative: the callback failure rolls back and keeps the exact first Throwable; misuse is a package lifecycle refusal.
    $failing = $owner->newTransaction();
    $boom = new DomainException('rejected');
    try {
        $failing->run(static function (Owner $context) use ($pdo, $plan, $boom): never {
            $context->newAttempt()->runByIdentity($pdo, $plan, 1, ['v' => 1]);

            throw $boom;
        });
        rootAssert(false, 'The callback failure must escape');
    } catch (DomainException $caught) {
        rootAssert($caught === $boom && $failing->failureOf($boom) === $failing->settlement(), 'The exact first Throwable is kept and maps to the root receipt');
    }
    rootAssert($failing->transactionOutcome() === Outcome::RolledBack && rootValue($observer, "SELECT v FROM $table WHERE id = 1") === '8', 'The failed unit rolled back');
    foreach ([static fn() => $failing->run(static fn(): null => null), static fn() => serialize($failing), static fn() => serialize($owner)] as $misuse) {
        try {
            $misuse();
            rootAssert(false, 'The lifecycle misuse must be refused');
        } catch (Throwable $refusal) {
            rootAssert($refusal instanceof TransactionLifecycleException && $refusal instanceof PhpPersistenceExceptionInterface, 'The refusal is the package lifecycle type');
        }
    }

    // Negative: explicit Owned inside a root is refused in memory and a raw active transaction is detected by the admission reads; neither sends a transaction control or writes.
    $owner->newTransaction()->run(static function (Owner $context) use ($pdo, $plan): void {
        $refused = $context->newAttempt();
        try {
            $refused->runByIdentity($pdo, $plan, 1, ['v' => 2], Ownership::Owned);
            rootAssert(false, 'An explicit Owned child must be refused');
        } catch (InvalidTransactionConfigurationException) {
            rootAssert($pdo->inTransaction(), 'The root transaction is untouched by the refusal');
        }
    });
    $pdo->beginTransaction();
    try {
        $owner->newTransaction()->run(static fn(): null => null);
        rootAssert(false, 'A raw Host transaction must not be adopted');
    } catch (InvalidTransactionConfigurationException) {
        rootAssert($pdo->inTransaction(), 'The Host transaction is untouched');
    }
    $pdo->rollBack();
    rootAssert(!$pdo->inTransaction() && rootValue($observer, "SELECT v FROM $table WHERE id = 1") === '8', 'No refused call wrote and the deliberate raw transaction is closed');
    $completed = true;
} finally {
    // Dropped only on a verified completed run with the Host session proven ended; the original failure is never replaced.
    unset($root, $failing, $owner, $children, $plan);
    $pdo = null;
    $outcome = rootCleanup($observer, $table, $session, $created, $completed);
    if ($outcome !== 'dropped') {
        fwrite(STDERR, "Fixture $table left in place ($outcome); it is left for the disposable cleanup.\n");
    }
}
if ($outcome !== 'dropped') {
    exit(1);
}
echo "Consumer bound root API verified.\n";
