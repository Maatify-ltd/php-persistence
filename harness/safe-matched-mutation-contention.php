<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOperationOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt;

require __DIR__ . '/vendor/autoload.php';

$setting = static function (string $key): string {
    $value = getenv('PHP_PERSISTENCE_IT_' . $key);
    if ($value === false || $value === '') {
        throw new RuntimeException('Missing consumer database field: ' . $key);
    }

    return $value;
};
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$database = $setting('DATABASE');
$dsn = 'mysql:host=' . $setting('HOST') . ';port=' . $setting('PORT') . ';dbname=' . $database;
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_PERSISTENT => false,
    PDO::ATTR_TIMEOUT => 5,
    Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
    Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => true,
];
$owner = new PDO($dsn, $setting('USER'), $setting('PASSWORD'), $options);
$contender = new PDO($dsn, $setting('USER'), $setting('PASSWORD'), $options);
$contender->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$contender->exec('SET SESSION innodb_lock_wait_timeout = 1');
$contender->exec('SET SESSION lock_wait_timeout = 5');
$table = 'consumer_matched_contend_' . bin2hex(random_bytes(5));
$plan = new SafeMatchedMutationPlan($database, $table, 'id', ['value']);
$contender->exec("CREATE TABLE $table (id INT PRIMARY KEY, value INT NOT NULL) ENGINE=InnoDB");

try {
    $contender->exec("INSERT INTO $table VALUES (1, 10), (2, 20)");
    $check($owner->beginTransaction(), 'Host did not start its transaction');
    $owner->exec("UPDATE $table SET value = 21 WHERE id = 2");
    $attempt = new PdoSafeMatchedMutationAttempt();
    $check($attempt->run($owner, $plan, 1, ['value' => 11], MatchedMutationOwnershipEnum::JoinHost), 'Expected a matched Host write');
    $receipt = $attempt->settlement();
    $check($receipt?->operationOutcome === MatchedMutationOperationOutcomeEnum::PendingHost
        && $receipt->disposition === MatchedMutationDispositionEnum::HostActiveConfirmed, 'Expected confirmed pending Host work');

    $select = $contender->query("SELECT value FROM $table ORDER BY id");
    $check(
        $select !== false && array_map('intval', $select->fetchAll(PDO::FETCH_COLUMN)) === [10, 20],
        'A different connection saw uncommitted Host writes',
    );
    $check($select->closeCursor(), 'Observer could not close its cursor');
    $competingSql = "UPDATE $table SET value = 12 WHERE id = 1";
    $driverCode = null;
    try {
        $contender->exec($competingSql);
    } catch (PDOException $error) {
        $driverCode = $error->errorInfo[1] ?? null;
    }
    $check($driverCode === 1205, 'Expected the pending Host transaction to retain the lock through the competing UPDATE');
    $check($owner->rollBack(), 'Host could not roll back its transaction after the contender timed out');
    $check($contender->exec($competingSql) === 1, 'Contender could not update the target after owner rollback');
    $select = $contender->query("SELECT value FROM $table ORDER BY id");
    $check(
        $select !== false && array_map('intval', $select->fetchAll(PDO::FETCH_COLUMN)) === [12, 20],
        'Contender update or rollback of earlier Host work was not observed',
    );
    $check($select->closeCursor(), 'Observer could not close its cursor');
} finally {
    unset($owner);
    $contender->exec("DROP TABLE $table");
}

echo "SAFE MATCHED MUTATION CONTENTION OK\n";
