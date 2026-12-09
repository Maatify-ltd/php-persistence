<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO as Evidence;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSiteEnum as Site;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum as Source;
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

/** The installed public surface checked here: class finality, private construction and clone, the runByIdentity and runByIntegerLookup parameter names, types, ownership default and return type, and the published ownership enum. */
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
// The STOP-2 integer lookup (DEC-055): the same parameter names, types, ownership default and return type.
$lookup = new ReflectionMethod(Bound::class, 'runByIntegerLookup');
$shape = static fn(ReflectionMethod $method): array => array_map(
    static fn(ReflectionParameter $parameter): array => [$parameter->getName(), (string) $parameter->getType(), $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : 'required'],
    $method->getParameters(),
);
boundAssert(
    $lookup->isPublic() && !$lookup->isStatic() && $shape($lookup) === $shape($run) && (string) $lookup->getReturnType() === 'bool',
    'Unexpected installed bound runByIntegerLookup signature',
);

// The U2 evidence surface: failureOf(), the readonly data-only view and its two enums, exactly as approved.
$failureOf = new ReflectionMethod(Owner::class, 'failureOf');
boundAssert(
    array_map(static fn(ReflectionParameter $parameter): array => [$parameter->getName(), (string) $parameter->getType()], $failureOf->getParameters()) === [['attempt', Bound::class], ['failure', Throwable::class]]
        && (string) $failureOf->getReturnType() === '?' . Evidence::class,
    'Unexpected installed failureOf signature',
);
$view = new ReflectionClass(Evidence::class);
boundAssert($view->isFinal() && $view->isReadOnly() && !$view->implementsInterface(JsonSerializable::class), 'The evidence view is final readonly and defines no serialization');
boundAssert(
    array_map(static fn(ReflectionProperty $property): array => [$property->getName(), (string) $property->getType(), $property->isPublic() && $property->isReadOnly()], $view->getProperties())
        === [['source', Source::class, true], ['site', '?' . Site::class, true], ['preCallErrorMode', '?int', true], ['sqlState', '?string', true], ['driverCode', '?int', true], ['verifiedTargetExecuteDuplicate', 'bool', true], ['settlement', MatchedMutationSettlementDTO::class, true]],
    'Unexpected installed evidence view fields',
);
boundAssert(array_column(Source::cases(), 'value') === ['LIBRARY_DETECTED', 'DRIVER_RETURNED_FAILURE', 'EXTERNAL_CALL_THREW', 'UNATTRIBUTED'], 'Unexpected failure source values');
boundAssert(count(Site::cases()) === 35 && Site::TargetUpdateExecute->value === 'TARGET_UPDATE_EXECUTE' && Site::TargetUpdateErrorMode->value === 'TARGET_UPDATE_ERROR_MODE', 'Unexpected failure site cases');

$pdo = boundConnection();
$observer = boundConnection();
$table = 'consumer_bound_' . bin2hex(random_bytes(5));
$schema = boundEnvironment('DATABASE');
$observer->exec("CREATE TABLE $table (id INT UNSIGNED NOT NULL PRIMARY KEY, v TINYINT NOT NULL, u INT NOT NULL, UNIQUE KEY uq (u)) ENGINE=InnoDB");

$completed = false;
try {
    $observer->exec("INSERT INTO $table VALUES (1,7,10),(2,7,20)");
    // The declared range is the reviewed physical domain of the INT UNSIGNED key.
    $plan = new SafeMatchedIdentityMutationPlan($schema, $table, ['id' => Domain::integer(0, '4294967295')], ['v', 'u']);
    $owner = Owner::strictIdentity($pdo);

    $attempt = $owner->newAttempt();
    boundAssert($attempt->settlement() === null, 'A fresh attempt has no receipt');
    boundAssert($attempt->runByIdentity($pdo, $plan, 1, ['v' => 8]), 'The identity must match');
    boundAssert($attempt->settlement()?->disposition === Disposition::IdleConfirmed && !$owner->isStopped(), 'A confirmed idle handback leaves the owner usable');
    boundAssert(boundValue($observer, "SELECT v FROM $table WHERE id = 1") === 8 || boundValue($observer, "SELECT v FROM $table WHERE id = 1") === '8', 'The write is durable');

    $missing = $owner->newAttempt();
    boundAssert(!$missing->runByIdentity($pdo, $plan, 999, ['v' => 9]) && $missing->settlement()?->disposition === Disposition::IdleConfirmed, 'A missing identity returns false after a confirmed idle handback');

    // The integer lookup: an absent in-range id and a value outside the declared range (maximum + 1, negative) are the
    // same locked read and, once it is actually empty and settled, an ordinary absence.
    foreach ([999, '4294967296', -1] as $absent) {
        $lookupAttempt = $owner->newAttempt();
        boundAssert(!$lookupAttempt->runByIntegerLookup($pdo, $plan, $absent, ['v' => 9]) && $lookupAttempt->settlement()?->disposition === Disposition::IdleConfirmed, 'An absent or outside-range lookup returns false after a confirmed idle handback');
    }
    $malformed = $owner->newAttempt();
    try {
        $malformed->runByIntegerLookup($pdo, $plan, '01', ['v' => 9]);
        boundAssert(false, 'A non-canonical lookup value must be refused');
    } catch (InvalidTransactionConfigurationException) {
        boundAssert($malformed->settlement()?->disposition === Disposition::NoAccess && !$owner->isStopped(), 'A malformed lookup is a known refusal');
    }

    // A repeated call and an explicit serialization are package lifecycle refusals; the first receipt stays.
    $receipt = $attempt->settlement();
    foreach ([
        static fn() => $attempt->runByIdentity($pdo, $plan, 1, ['v' => 9]),
        static fn() => $attempt->runByIntegerLookup($pdo, $plan, 1, ['v' => 9]),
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

    // Basic, outside a root, is Owned only. A foreign connection and an explicit JoinHost are refused in memory with NoAccess; a Host
    // transaction is detected by the admission reads and refused before any transaction control or write.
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

    // E1, positive: a real persisted duplicate key is verified at the intended UPDATE execute, and the original
    // exact PDOException is kept. Evidence is classification only: nothing is converted and nothing is retried.
    boundAssert($attempt->settlement() === $receipt && $owner->failureOf($attempt, new RuntimeException('not its failure')) === null, 'A normal return and an unrelated Throwable have no evidence');
    $duplicate = $owner->newAttempt();
    $original = null;
    try {
        $duplicate->runByIdentity($pdo, $plan, 1, ['u' => 20]);
        boundAssert(false, 'The unique key must reject the UPDATE');
    } catch (PDOException $original) {
    }
    $evidence = $owner->failureOf($duplicate, $original);
    boundAssert(
        $evidence instanceof Evidence
            && $evidence->source === Source::ExternalCallThrew
            && $evidence->site === Site::TargetUpdateExecute
            && $evidence->preCallErrorMode === PDO::ERRMODE_EXCEPTION
            && $evidence->sqlState === '23000'
            && $evidence->driverCode === 1062
            && $evidence->verifiedTargetExecuteDuplicate === true
            && $evidence->settlement === $duplicate->settlement()
            && $evidence->settlement->disposition === Disposition::IdleConfirmed,
        'A real duplicate key must be verified with the exact evidence',
    );
    boundAssert($owner->failureOf($duplicate, new PDOException('translated', 0, $original)) === null && boundValue($observer, "SELECT u FROM $table WHERE id = 1") == 10, 'A translated Throwable has no evidence and the rejected UPDATE changed nothing');
    try {
        $evidence->settlement = $evidence->settlement;
        boundAssert(false, 'The evidence view is readonly');
    } catch (Error $readonly) {
        boundAssert(str_contains($readonly->getMessage(), 'readonly'), 'The evidence view is immutable');
    }

    // E1, negative: another real server failure keeps its verified codes but is never classified as a duplicate.
    $range = $owner->newAttempt();
    $rangeFailure = null;
    try {
        $range->runByIdentity($pdo, $plan, 1, ['v' => 500]);
        boundAssert(false, 'An out of range value must be rejected in strict mode');
    } catch (PDOException $rangeFailure) {
    }
    $rangeEvidence = $owner->failureOf($range, $rangeFailure);
    boundAssert(
        $rangeEvidence instanceof Evidence
            && $rangeEvidence->site === Site::TargetUpdateExecute
            && $rangeEvidence->sqlState === '22003'
            && $rangeEvidence->driverCode === 1264
            && $rangeEvidence->verifiedTargetExecuteDuplicate === false,
        'A non-duplicate server failure is never the duplicate classification',
    );
    boundAssert(!$owner->isStopped() && $owner->newAttempt()->runByIdentity($pdo, $plan, 1, ['v' => 9]), 'Rolled back failures leave the owner usable');
    $completed = true;
} finally {
    // Release every alias, including the loop variables. A failed run keeps its first error and sends no DDL: the
    // session end is not confirmed and the fixture belongs to the disposable consumer database.
    unset($owner, $attempt, $missing, $lookupAttempt, $malformed, $joined, $refusedAttempt, $connection, $foreign, $duplicate, $original, $evidence, $range, $rangeFailure, $rangeEvidence, $pdo);
    if ($completed) {
        $observer->exec("DROP TABLE IF EXISTS $table");
    } else {
        fwrite(STDERR, "Fixture $table left in place: the run did not finish.\n");
    }
}

echo "BOUND MATCHED IDENTITY MUTATION PUBLIC API OK\n";
