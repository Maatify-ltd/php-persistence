<?php

declare(strict_types=1);

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum as Disposition;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationOwnershipEnum as Ownership;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt as Attempt;

require __DIR__ . '/vendor/autoload.php';

function matchedAssert(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

function matchedEnvironment(string $name): string
{
    $value = getenv('PHP_PERSISTENCE_IT_' . $name);
    if (!is_string($value) || $value === '') {
        throw new RuntimeException('Missing consumer database field: ' . $name);
    }

    return $value;
}

function matchedConnection(): PDO
{
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
        Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
        Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => true,
    ];

    return new PDO(
        'mysql:host=' . matchedEnvironment('HOST') . ';port=' . matchedEnvironment('PORT') . ';dbname=' . matchedEnvironment('DATABASE'),
        matchedEnvironment('USER'),
        matchedEnvironment('PASSWORD'),
        $options,
    );
}

function matchedScalar(PDO $pdo, string $sql): mixed
{
    $statement = $pdo->query($sql);
    if (!$statement instanceof PDOStatement) {
        throw new RuntimeException('Cannot execute a consumer fixture read.');
    }
    $value = $statement->fetchColumn();
    matchedAssert($statement->closeCursor(), 'Cannot close a consumer fixture read');

    return $value;
}

/**
 * Models a Repository that only calls a mutation after taking its own named
 * lock and beginning its own transaction. The outer owner consults this
 * adapter's decision before issuing lock release or transaction control.
 *
 * @return array{error: ?Throwable, driverCode: ?int, commands: list<string>}
 */
function matchedAdapter(PDO $pdo, SafeMatchedMutationPlan $plan, string $label, string $lock): array
{
    $attempt = new Attempt();
    $error = null;
    $driverCode = null;
    $commands = [];
    try {
        $attempt->run($pdo, $plan, 10, ['label' => $label], Ownership::JoinHost);
    } catch (Throwable $failure) {
        $error = $failure;
        $driverCode = $attempt->settlement()?->driverCode;
        if ($failure instanceof PDOException) {
            $firstDriverCode = $failure->errorInfo[1] ?? null;
            $driverCode = is_int($firstDriverCode) ? $firstDriverCode : $driverCode;
        }
    }

    if ($attempt->settlement()?->disposition !== Disposition::HostActiveConfirmed) {
        return ['error' => $error, 'driverCode' => $driverCode, 'commands' => $commands];
    }

    // The values below are fixture-generated names made of ASCII hex digits.
    // An unsafe receipt never reaches the named-lock or outer-transaction SQL.
    try {
        $commands[] = 'release-named-lock';
        matchedAssert(in_array(matchedScalar($pdo, "SELECT RELEASE_LOCK('$lock')"), [1, '1'], true), 'Host must release its own named lock');
        $commands[] = $error === null ? 'commit' : 'rollback';
        if ($error === null) {
            matchedAssert($pdo->commit(), 'Host failed to commit');
        } else {
            matchedAssert($pdo->rollBack(), 'Host failed to roll back');
        }
    } catch (Throwable $cleanup) {
        $error ??= $cleanup;
    }

    return ['error' => $error, 'driverCode' => $driverCode, 'commands' => $commands];
}

$observer = matchedConnection();
$observer->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$table = 'consumer_matched_' . bin2hex(random_bytes(5));
$lock = 'consumer_matched_' . bin2hex(random_bytes(5));
$plan = new SafeMatchedMutationPlan(matchedEnvironment('DATABASE'), $table, 'catalog_id', ['label']);
$observer->exec("CREATE TABLE $table (id INT PRIMARY KEY, catalog_id INT NOT NULL UNIQUE, label VARCHAR(32) NOT NULL UNIQUE) ENGINE=InnoDB");

try {
    $observer->exec("INSERT INTO $table VALUES (1, 10, 'original'), (2, 20, 'taken')");
    $caller = matchedConnection();
    matchedAssert(in_array(matchedScalar($caller, "SELECT GET_LOCK('$lock', 0)"), [1, '1'], true), 'Host must acquire its named lock');
    $caller->beginTransaction();
    $caller->exec("INSERT INTO $table VALUES (3, 30, 'marker')");
    $duplicate = matchedAdapter($caller, $plan, 'taken', $lock);
    matchedAssert($duplicate['error'] instanceof PDOException && $duplicate['driverCode'] === 1062, 'Adapter must see the original duplicate error and code');
    matchedAssert($duplicate['commands'] === ['release-named-lock', 'rollback'], 'Confirmed local undo leaves the outer owner in charge');
    matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=10") === 'original', 'Failed update did not change the target');
    matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=30") === false, 'Outer rollback ended the marker');

    $caller = matchedConnection();
    matchedAssert(in_array(matchedScalar($caller, "SELECT GET_LOCK('$lock', 0)"), [1, '1'], true), 'Host must reacquire the named lock');
    $caller->beginTransaction();
    $caller->exec("INSERT INTO $table VALUES (3, 30, 'kept_marker')");
    $success = matchedAdapter($caller, $plan, 'committed', $lock);
    matchedAssert($success['error'] === null && $success['commands'] === ['release-named-lock', 'commit'], 'Outer owner commits only after confirmed Host continuity');
    matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=10") === 'committed', 'Host commit published the matched update');
    matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=30") === 'kept_marker', 'Host commit kept its earlier marker');
    $observer->exec("UPDATE $table SET label='original' WHERE catalog_id=10");
    $observer->exec("DELETE FROM $table WHERE catalog_id=30");

    $caller = matchedConnection();
    matchedAssert(in_array(matchedScalar($caller, "SELECT GET_LOCK('$lock', 0)"), [1, '1'], true), 'Host must reacquire its named lock before the unsafe attempt');
    $session = matchedScalar($caller, 'SELECT CONNECTION_ID()');
    matchedAssert(is_int($session) && $session > 0, 'Expected the fixture connection ID');
    $caller->beginTransaction();
    $caller->exec("INSERT INTO $table VALUES (3, 30, 'lost_marker')");
    $observer->exec("KILL CONNECTION $session");
    $unsafe = matchedAdapter($caller, $plan, 'must_not_apply', $lock);
    matchedAssert($unsafe['error'] instanceof Throwable && $unsafe['commands'] === [], 'Outer owner must not submit SQL after retirement');
    $rejected = new Attempt();
    try {
        $rejected->run($caller, $plan, 10, ['label' => 'must_not_apply'], Ownership::JoinHost);
        throw new LogicException('A retired object accepted another mutation.');
    } catch (Throwable) {
        matchedAssert($rejected->settlement()?->disposition === Disposition::NoAccess, 'The retired object must be rejected before SQL');
    }
    matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=10") === 'original', 'Unsafe path did not change the target');
    matchedAssert(matchedScalar($observer, "SELECT label FROM $table WHERE catalog_id=30") === false, 'Lost transaction did not publish the marker');
} finally {
    unset($caller);
    $observer->exec("DROP TABLE IF EXISTS $table");
}

echo "SAFE MATCHED MUTATION PUBLIC API OK\n";
