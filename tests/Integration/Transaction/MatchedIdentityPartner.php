<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/**
 * Test worker for a locking read that really waits on a competing writer. The parent owns the competing
 * write, observes this worker's blocked query, and then commits. The identity is the Eligibility-shaped
 * four-column binary key of the parent's disposable fixture.
 *
 * @return non-empty-string
 */
function matchedIdentityPartnerSetting(string $name): string
{
    $value = getenv('PHP_PERSISTENCE_IT_' . $name);
    if ($value === false || $value === '') {
        throw new RuntimeException('Missing disposable Integration environment.');
    }

    return $value;
}

$table = $argv[1] ?? '';
$effect = $argv[2] ?? '';
$waitSeconds = (int) ($argv[3] ?? '15');
if (preg_match('/\Ait_[0-9a-f]{12}_rules\z/', $table) !== 1 || $effect === '' || $waitSeconds < 1 || $waitSeconds > 15) {
    throw new InvalidArgumentException('The worker requires a disposable identity fixture, an effect and a bounded wait.');
}

$schema = matchedIdentityPartnerSetting('DATABASE');
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_PERSISTENT => false,
    PDO::ATTR_TIMEOUT => 10,
    Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
    Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => true,
];
$pdo = new PDO(
    'mysql:host=' . matchedIdentityPartnerSetting('HOST') . ';port=' . matchedIdentityPartnerSetting('PORT') . ';dbname=' . $schema . ';charset=utf8mb4',
    matchedIdentityPartnerSetting('USER'),
    matchedIdentityPartnerSetting('PASSWORD'),
    $options,
);
$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
$pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . $waitSeconds);
$session = $pdo->query('SELECT CONNECTION_ID()');
if ($session === false) {
    throw new RuntimeException('The worker did not identify its database session.');
}
$connectionId = $session->fetchColumn();
if ((!is_int($connectionId) && !is_string($connectionId)) || !$session->closeCursor()) {
    throw new RuntimeException('The worker did not obtain and close its session result.');
}
echo "READY {$connectionId}\n";
fflush(STDOUT);
if (trim((string) fgets(STDIN)) !== 'GO') {
    throw new RuntimeException('The worker did not receive the proceed barrier.');
}

$binary = MatchedMutationIdentityDomain::binary();
$attempt = new PdoSafeMatchedMutationAttempt();
try {
    $matched = $attempt->runByIdentity(
        $pdo,
        new SafeMatchedIdentityMutationPlan($schema, $table, ['st' => $binary, 'sid' => $binary, 'dk' => $binary, 'dv' => $binary], ['effect']),
        ['st' => 'user', 'sid' => '42', 'dk' => 'country', 'dv' => 'EG'],
        ['effect' => $effect],
    );
} catch (Throwable) {
    $receipt = $attempt->settlement();
    if ($receipt === null) {
        throw new RuntimeException('The worker failed without a receipt.');
    }
    echo 'FAILED ' . ($receipt->driverCode ?? 'none') . ' ' . ($receipt->failureStage->name ?? 'none') . ' ' . $receipt->disposition->name . "\n";
    fflush(STDOUT);
    exit(0);
}
if ($pdo->inTransaction() || $attempt->settlement()?->disposition !== MatchedMutationDispositionEnum::IdleConfirmed) {
    throw new RuntimeException('The worker did not confirm its Owned settlement.');
}
echo ($matched ? 'MATCHED' : 'NO MATCH') . "\n";
fflush(STDOUT);
