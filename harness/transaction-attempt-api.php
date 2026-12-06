<?php

declare(strict_types=1);

/** Validates the installed transaction attempt signatures and receipt codes using production Composer autoload. */

use Maatify\PhpPersistence\Transaction\Command\TransactionDecisionCommand;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum;
use Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException;
use Maatify\PhpPersistence\Transaction\Repository\PdoOneShotTransactionAttempt;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt;

require __DIR__ . '/vendor/autoload.php';

$runParameters = [
    ['pdo', PDO::class],
    ['callback', 'callable'],
];
$signatures = [
    [PdoTransactionAttempt::class, '__construct', '', []],
    [PdoTransactionAttempt::class, 'run', 'mixed', $runParameters],
    [PdoTransactionAttempt::class, 'runWithDecision', 'mixed', $runParameters],
    [PdoTransactionAttempt::class, 'settlement', '?' . TransactionAttemptSettlementDTO::class, []],
    [PdoOneShotTransactionAttempt::class, '__construct', '', []],
    [PdoOneShotTransactionAttempt::class, 'run', 'mixed', $runParameters],
    [PdoOneShotTransactionAttempt::class, 'runWithDecision', 'mixed', $runParameters],
    [PdoOneShotTransactionAttempt::class, 'settlement', '?' . TransactionAttemptSettlementDTO::class, []],
    [TransactionAttemptSettlementDTO::class, 'jsonSerialize', 'array', []],
];

foreach ($signatures as [$class, $name, $return, $parameters]) {
    $method = new ReflectionMethod($class, $name);
    $actual = array_map(static fn(ReflectionParameter $parameter): array => [$parameter->getName(), (string) $parameter->getType()], $method->getParameters());

    if (! $method->isPublic() || $method->isStatic() || (string) $method->getReturnType() !== $return || $actual !== $parameters) {
        throw new RuntimeException('Unexpected installed transaction attempt signature: ' . $class . '::' . $name);
    }
}

$payload = new stdClass();
if (array_column(TransactionAttemptOwnershipEnum::cases(), 'value') !== ['NOT_ADMITTED', 'OWNED', 'HOST_SAVEPOINT']
    || array_column(TransactionAttemptOperationOutcomeEnum::cases(), 'value') !== ['NOT_RUN', 'PENDING_HOST', 'COMMITTED', 'ROLLED_BACK', 'LOCAL_UNDONE', 'UNKNOWN']
    || array_column(TransactionAttemptHostActionEnum::cases(), 'value') !== ['NONE', 'RESOLVE_HOST_SCOPE', 'STOP_AND_RECONCILE_CONNECTION']
    || TransactionDecisionCommand::discard($payload)->payload !== $payload
    || (new PdoTransactionAttempt())->settlement() !== null
    || (new PdoOneShotTransactionAttempt())->settlement() !== null
) {
    throw new RuntimeException('Unexpected installed transaction attempt contract.');
}

// The legacy facade keeps its native refusal; the replacement refuses with a package exception.
$refusals = [];
foreach ([PdoTransactionAttempt::class, PdoOneShotTransactionAttempt::class] as $facade) {
    try {
        serialize(new $facade());
    } catch (Throwable $refusal) {
        $refusals[$facade] = $refusal;
    }
}
if (! ($refusals[PdoTransactionAttempt::class] ?? null) instanceof LogicException
    || ($refusals[PdoOneShotTransactionAttempt::class] ?? null) instanceof LogicException
    || ! ($refusals[PdoOneShotTransactionAttempt::class] ?? null) instanceof TransactionLifecycleException
) {
    throw new RuntimeException('Unexpected installed transaction attempt lifecycle refusals.');
}

echo "TRANSACTION ATTEMPT PUBLIC API OK\n";
