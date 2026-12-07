<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt as Bound;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner as Owner;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;

require __DIR__ . '/vendor/autoload.php';

function boundAssert(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

function boundEnvironment(string $name): string
{
    $value = getenv('PHP_PERSISTENCE_IT_' . $name);
    if (!is_string($value) || $value === '') {
        throw new RuntimeException('Missing consumer database field: ' . $name);
    }

    return $value;
}

function boundConnection(): PDO
{
    return new PDO(
        'mysql:host=' . boundEnvironment('HOST') . ';port=' . boundEnvironment('PORT') . ';dbname=' . boundEnvironment('DATABASE') . ';charset=utf8mb4',
        boundEnvironment('USER'),
        boundEnvironment('PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5, PDO::ATTR_EMULATE_PREPARES => true, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false],
    );
}

function boundValue(PDO $pdo, string $sql): mixed
{
    $statement = $pdo->query($sql);
    if (!$statement instanceof PDOStatement) {
        throw new RuntimeException('Cannot execute a consumer fixture read.');
    }
    $value = $statement->fetchColumn();
    boundAssert($statement->closeCursor(), 'Cannot close a consumer fixture read');

    return $value;
}

/** The installed public surface checked here: class finality, private construction and clone, the runByIdentity parameter names, types, ownership default and return type, and the published ownership enum. */
foreach ([Owner::class, Bound::class] as $class) {
    $reflection = new ReflectionClass($class);
    boundAssert($reflection->isFinal() && $reflection->getConstructor()?->isPrivate() === true && $reflection->getMethod('__clone')->isPrivate(), "$class is final, privately constructed and not cloneable");
}
$run = new ReflectionMethod(Bound::class, 'runByIdentity');
boundAssert(
    array_map(static fn(ReflectionParameter $parameter): array => [$parameter->getName(), (string) $parameter->getType()], $run->getParameters())
        === [['pdo', PDO::class], ['plan', SafeMatchedIdentityMutationPlan::class], ['identity', 'mixed'], ['assignments', 'array'], ['ownership', '?' . Ownership::class]]
        && (string) $run->getReturnType() === 'bool',
    'Unexpected installed bound runByIdentity signature',
);
boundAssert(array_column(Ownership::cases(), 'name') === ['Owned', 'JoinHost'], 'The published ownership enum must not gain a case');
$ownershipParameter = $run->getParameters()[4];
boundAssert($ownershipParameter->isDefaultValueAvailable() && $ownershipParameter->getDefaultValue() === null && $ownershipParameter->allowsNull(), 'The installed ownership default must be null');

$pdo = boundConnection();
$observer = boundConnection();
$table = 'consumer_bound_' . bin2hex(random_bytes(5));
$schema = boundEnvironment('DATABASE');
$observer->exec("CREATE TABLE $table (id INT PRIMARY KEY, v TINYINT NOT NULL) ENGINE=InnoDB");

$completed = false;
try {
    $observer->exec("INSERT INTO $table VALUES (1,7),(2,7)");
    $plan = new SafeMatchedIdentityMutationPlan($schema, $table, ['id' => Domain::integer(0, 999)], ['v']);
    $owner = Owner::strictIdentity($pdo);

    $attempt = $owner->newAttempt();
    boundAssert($attempt->settlement() === null, 'A fresh attempt has no receipt');
    boundAssert($attempt->runByIdentity($pdo, $plan, 1, ['v' => 8]), 'The identity must match');
    boundAssert($attempt->settlement()?->disposition === Disposition::IdleConfirmed && !$owner->isStopped(), 'A confirmed idle handback leaves the owner usable');
    boundAssert(boundValue($observer, "SELECT v FROM $table WHERE id = 1") === 8 || boundValue($observer, "SELECT v FROM $table WHERE id = 1") === '8', 'The write is durable');

    $missing = $owner->newAttempt();
    boundAssert(!$missing->runByIdentity($pdo, $plan, 999, ['v' => 9]) && $missing->settlement()?->disposition === Disposition::IdleConfirmed, 'A missing identity returns false after a confirmed idle handback');

    // A repeated call and an explicit serialization are package lifecycle refusals; the first receipt stays.
    $receipt = $attempt->settlement();
    foreach ([
        static fn() => $attempt->runByIdentity($pdo, $plan, 1, ['v' => 9]),
        static fn() => serialize($attempt),
        static fn() => serialize($owner),
    ] as $refused) {
        try {
            $refused();
            boundAssert(false, 'The lifecycle misuse must be refused');
        } catch (Throwable $refusal) {
            boundAssert($refusal instanceof TransactionLifecycleException && $refusal instanceof PhpPersistenceExceptionInterface && !$refusal instanceof LogicException, 'The refusal is the package lifecycle type');
        }
    }
    boundAssert($attempt->settlement() === $receipt, 'The first receipt is unchanged');

    // Owned only: a foreign connection, an explicit JoinHost and a Host transaction are refused with nothing sent.
    $foreign = boundConnection();
    foreach ([[$foreign, null], [$pdo, Ownership::JoinHost]] as [$connection, $mode]) {
        $refusedAttempt = $owner->newAttempt();
        try {
            $refusedAttempt->runByIdentity($connection, $plan, 1, ['v' => 9], $mode);
            boundAssert(false, 'The ineligible call must be refused');
        } catch (InvalidTransactionConfigurationException) {
            boundAssert($refusedAttempt->settlement()?->disposition === Disposition::NoAccess, 'A known refusal grants no access');
        }
    }
    $pdo->beginTransaction();
    $joined = $owner->newAttempt();
    try {
        $joined->runByIdentity($pdo, $plan, 1, ['v' => 9]);
        boundAssert(false, 'A raw Host transaction must not be joined');
    } catch (InvalidTransactionConfigurationException) {
        boundAssert($pdo->inTransaction() && $joined->settlement()?->disposition === Disposition::NoAccess, 'The Host transaction is untouched');
    }
    $pdo->rollBack();
    boundAssert(boundValue($observer, "SELECT v FROM $table WHERE id = 1") == 8, 'No refused call wrote');
    boundAssert($owner->newAttempt()->runByIdentity($pdo, $plan, 1, ['v' => 9]), 'Known refusals leave the owner usable');
    $completed = true;
} finally {
    // Release every alias, including the loop variables. A failed run keeps its first error and sends no DDL: the
    // session end is not confirmed and the fixture belongs to the disposable consumer database.
    unset($owner, $attempt, $missing, $joined, $refusedAttempt, $connection, $foreign, $pdo);
    if ($completed) {
        $observer->exec("DROP TABLE IF EXISTS $table");
    } else {
        fwrite(STDERR, "Fixture $table left in place: the run did not finish.\n");
    }
}

echo "BOUND MATCHED IDENTITY MUTATION PUBLIC API OK\n";
