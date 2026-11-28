<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/**
 * Test worker for an actual blocked locking read. The parent owns the
 * competing write, observes this worker's blocked query, and then commits.
 *
 * @return non-empty-string
 */
function matchedPartnerSetting(string $name): string
{
    $value = getenv('PHP_PERSISTENCE_IT_' . $name);
    if ($value === false || $value === '') {
        throw new RuntimeException('Missing disposable Integration environment.');
    }

    return $value;
}

$table = $argv[1] ?? '';
$key = $argv[2] ?? '';
if (preg_match('/\Ait_[0-9a-f]{12}_matched\z/', $table) !== 1 || !in_array($key, ['id', 'target_id'], true)) {
    throw new InvalidArgumentException('The worker requires a disposable matched fixture and key.');
}

$schema = matchedPartnerSetting('DATABASE');
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_PERSISTENT => false,
    PDO::ATTR_TIMEOUT => 10,
    Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
    Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => true,
];
$pdo = new PDO(
    'mysql:host=' . matchedPartnerSetting('HOST') . ';port=' . matchedPartnerSetting('PORT') . ';dbname=' . $schema,
    matchedPartnerSetting('USER'),
    matchedPartnerSetting('PASSWORD'),
    $options,
);
$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 15');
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

$attempt = new PdoSafeMatchedMutationAttempt();
$matched = $attempt->run(
    $pdo,
    new SafeMatchedMutationPlan($schema, $table, $key, ['v']),
    $key === 'id' ? 7 : 8,
    ['v' => 99],
    MatchedMutationOwnershipEnum::Owned,
);
if ($pdo->inTransaction() || $attempt->settlement()?->disposition !== MatchedMutationDispositionEnum::IdleConfirmed) {
    throw new RuntimeException('The worker did not confirm its Owned settlement.');
}
echo ($matched ? 'MATCHED' : 'NO MATCH') . "\n";
fflush(STDOUT);
