<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum as Effect;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain as Domain;

require __DIR__ . '/vendor/autoload.php';

function identityAssert(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

function identityEnvironment(string $name): string
{
    $value = getenv('PHP_PERSISTENCE_IT_' . $name);
    if (!is_string($value) || $value === '') {
        throw new RuntimeException('Missing consumer database field: ' . $name);
    }

    return $value;
}

/** An eligible PDO built by the Host with multi-statements off. Emulated prepares are the default and the identity path admits them. */
function identityConnection(bool $native = false): PDO
{
    return new PDO(
        'mysql:host=' . identityEnvironment('HOST') . ';port=' . identityEnvironment('PORT') . ';dbname=' . identityEnvironment('DATABASE') . ';charset=utf8mb4',
        identityEnvironment('USER'),
        identityEnvironment('PASSWORD'),
        // The Host builds an eligible PDO: the library cannot switch multi-statements off afterwards.
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5, PDO::ATTR_EMULATE_PREPARES => !$native, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false],
    );
}

function identityValue(PDO $pdo, string $sql): mixed
{
    $statement = $pdo->query($sql);
    if (!$statement instanceof PDOStatement) {
        throw new RuntimeException('Cannot execute a consumer fixture read.');
    }
    $value = $statement->fetchColumn();
    identityAssert($statement->closeCursor(), 'Cannot close a consumer fixture read');

    return $value;
}

/** The installed public surface is exactly what the candidate promises. */
$run = new ReflectionMethod(Attempt::class, 'runByIdentity');
$actual = array_map(static fn(ReflectionParameter $parameter): array => [$parameter->getName(), (string) $parameter->getType()], $run->getParameters());
identityAssert(
    $run->isPublic() && !$run->isStatic() && (string) $run->getReturnType() === 'bool'
        && $actual === [['pdo', PDO::class], ['plan', SafeMatchedIdentityMutationPlan::class], ['identity', 'mixed'], ['assignments', 'array'], ['ownership', '?' . Ownership::class]],
    'Unexpected installed runByIdentity signature',
);
identityAssert(array_column(Ownership::cases(), 'name') === ['Owned', 'JoinHost'], 'The published ownership enum must not gain a case');
$attemptClass = new ReflectionClass(Attempt::class);
identityAssert(
    str_contains((string) $attemptClass->getConstructor()?->getDocComment(), '@deprecated') && !str_contains((string) $attemptClass->getDocComment(), '@deprecated')
        && !str_contains((string) $attemptClass->getMethod('withLifecycleFailures')->getDocComment(), '@deprecated')
        && !str_contains((string) $attemptClass->getMethod('runByIdentity')->getDocComment(), '@deprecated'),
    'The installed @deprecated marker is on the constructor and absent from the class, withLifecycleFailures() and runByIdentity() (the unit test covers every method)',
);
identityAssert((new ReflectionClass(Domain::class))->isFinal() && (new ReflectionClass(SafeMatchedIdentityMutationPlan::class))->isFinal(), 'The identity types are final');

$pdo = identityConnection();
$observer = identityConnection();
$table = 'consumer_identity_' . bin2hex(random_bytes(5));
$schema = identityEnvironment('DATABASE');
$observer->exec("CREATE TABLE $table (tenant_id BIGINT UNSIGNED NOT NULL, code VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, token VARBINARY(16) NOT NULL, n INT NOT NULL DEFAULT 0, label VARCHAR(16) NOT NULL DEFAULT '', PRIMARY KEY (tenant_id, code, token), UNIQUE KEY uq_n (n)) ENGINE=InnoDB");

try {
    $observer->exec("INSERT INTO $table (tenant_id, code, token, n) VALUES (18446744073709551615, 'ABC-001', 0x00ff, 1), (42, 'ABC-001', 0x00ff, 2), (42, 'ABC-002', 0x0001, 3)");
    $plan = new SafeMatchedIdentityMutationPlan($schema, $table, [
        'tenant_id' => Domain::integer(0, '18446744073709551615'),
        'code' => Domain::text(),
        'token' => Domain::binary(),
    ], ['label']);

    // Basic: automatic Owned on an idle session. Identity order is free and the largest unsigned key stays exact.
    $owned = new Attempt();
    identityAssert($owned->runByIdentity($pdo, $plan, ['token' => "\x00\xff", 'code' => 'ABC-001', 'tenant_id' => '18446744073709551615'], ['label' => 'max']), 'The unsigned maximum identity must match');
    identityAssert($owned->settlement()?->disposition === Disposition::IdleConfirmed, 'Automatic Owned must confirm the idle session');
    identityAssert(identityValue($observer, "SELECT GROUP_CONCAT(label ORDER BY n) FROM $table") === 'max,,', 'Only the maximum-key row changed and it is durable');

    // Basic: automatic JoinHost inside the caller's transaction; true is pending there.
    $pdo->beginTransaction();
    $joined = new Attempt();
    identityAssert($joined->runByIdentity($pdo, $plan, ['tenant_id' => 42, 'code' => 'ABC-001', 'token' => "\x00\xff"], ['label' => 'pending']), 'The joined identity must match');
    identityAssert($joined->settlement()?->operationOutcome === Effect::PendingHost, 'Joined success is pending the caller');
    identityAssert(identityValue($observer, "SELECT label FROM $table WHERE n = 2") === '', 'The pending change is not visible to other sessions');
    $pdo->rollBack();
    identityAssert(identityValue($observer, "SELECT label FROM $table WHERE n = 2") === '', 'The Host rollback removed the pending change');

    // Professional: an explicit mismatch is refused and nothing is started.
    $pdo->beginTransaction();
    $mismatch = new Attempt();
    $refused = false;
    try {
        $mismatch->runByIdentity($pdo, $plan, ['tenant_id' => 42, 'code' => 'ABC-001', 'token' => "\x00\xff"], ['label' => 'never'], Ownership::Owned);
    } catch (InvalidTransactionConfigurationException) {
        $refused = true;
    }
    identityAssert($refused && $mismatch->settlement()?->disposition === Disposition::NoAccess && $pdo->inTransaction(), 'An explicit Owned inside a Host transaction is refused without effect');
    $pdo->rollBack();

    // Coexistence: the published integer path keeps its native-prepares requirement and still works beside the new one.
    $legacyPlan = new SafeMatchedMutationPlan($schema, $table, 'n', ['label']);
    $rejected = new Attempt();
    $emulatedRefused = false;
    try {
        $rejected->run($pdo, $legacyPlan, 3, ['label' => 'legacy'], Ownership::Owned);
    } catch (InvalidTransactionConfigurationException) {
        $emulatedRefused = true;
    }
    identityAssert($emulatedRefused, 'The published integer path still refuses emulated prepares');
    $native = identityConnection(native: true);
    $legacy = new Attempt();
    identityAssert($legacy->run($native, $legacyPlan, 3, ['label' => 'legacy'], Ownership::Owned), 'The published integer path must still match');
    identityAssert(identityValue($observer, "SELECT label FROM $table WHERE n = 3") === 'legacy', 'The published path committed');
    $missing = new Attempt();
    identityAssert(!$missing->runByIdentity($pdo, $plan, ['tenant_id' => 1, 'code' => 'none', 'token' => 'x'], ['label' => 'x']) && $missing->settlement() instanceof MatchedMutationSettlementDTO, 'A missing identity returns false with a receipt');

    // Lifecycle refusals (Added in 1.2.0): the published default keeps LogicException; both new profiles use the package refusal.
    // The refusal precedes validation, claim and driver access, and never replaces the first receipt.
    $absent = ['tenant_id' => 1, 'code' => 'none', 'token' => 'x'];
    foreach (['default' => [new Attempt(), false], 'lifecycle' => [Attempt::withLifecycleFailures(), true], 'guarded' => [Attempt::withGuardedNonStrict(), true]] as $profile => [$subject, $package]) {
        identityAssert(!$subject->runByIdentity($pdo, $plan, $absent, ['label' => 'x']), "The $profile attempt first call returns false");
        $first = $subject->settlement();
        foreach ([
            static fn() => $subject->runByIdentity($pdo, $plan, $absent, ['label' => 'y']),
            static fn() => $subject->run($pdo, new SafeMatchedMutationPlan($schema, 'unused', 'n', ['label']), 0, ['label' => 'y'], Ownership::Owned),
        ] as $again) {
            try {
                $again();
                identityAssert(false, "The $profile attempt must refuse a second call");
            } catch (Throwable $refusal) {
                identityAssert($package
                    ? $refusal instanceof TransactionLifecycleException && !$refusal instanceof LogicException && $refusal instanceof PhpPersistenceExceptionInterface
                    : $refusal::class === LogicException::class, "The $profile refusal type is the expected one");
            }
            identityAssert($subject->settlement() === $first, "The $profile first receipt is unchanged");
        }
        $restored = unserialize(serialize($subject));
        identityAssert($restored instanceof Attempt && $restored->settlement() == $first, "The $profile consumed attempt round-trips with its receipt");
        try {
            $restored->runByIdentity($pdo, $plan, $absent, ['label' => 'z']);
            identityAssert(false, "The restored $profile attempt stays consumed");
        } catch (Throwable $refusal) {
            identityAssert($package ? $refusal instanceof TransactionLifecycleException : $refusal::class === LogicException::class, "The restored $profile attempt keeps its refusal type");
        }
    }
} finally {
    unset($pdo);
    $observer->exec("DROP TABLE IF EXISTS $table");
}

echo "SAFE MATCHED IDENTITY MUTATION PUBLIC API OK\n";
