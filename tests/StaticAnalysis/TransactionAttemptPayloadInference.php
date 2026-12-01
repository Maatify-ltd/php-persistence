<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\StaticAnalysis;

use Maatify\PhpPersistence\Transaction\Command\TransactionDecisionCommand;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt;
use PDO;
use stdClass;

/**
 * Static-analysis proof, never executed: PHPStan infers the caller's payload type
 * through runWithDecision() from the apply() or discard() payload, including the
 * default null. Each declared return type fails the analysis when the inference is
 * lost, because a mixed or a different payload type does not satisfy it. The
 * negative direction is proved by TransactionAttemptPayloadInferenceRegressionTest.
 */
final class TransactionAttemptPayloadInference
{
    public function scalarPayload(PdoTransactionAttempt $attempt, PDO $pdo): int
    {
        return $attempt->runWithDecision($pdo, static fn(): TransactionDecisionCommand => TransactionDecisionCommand::apply(7));
    }

    public function objectPayload(PdoTransactionAttempt $attempt, PDO $pdo): stdClass
    {
        return $attempt->runWithDecision($pdo, static fn(): TransactionDecisionCommand => TransactionDecisionCommand::discard(new stdClass()));
    }

    public function boolPayload(PdoTransactionAttempt $attempt, PDO $pdo): bool
    {
        return $attempt->runWithDecision($pdo, static fn(): TransactionDecisionCommand => TransactionDecisionCommand::discard(false));
    }

    public function defaultNullPayload(PdoTransactionAttempt $attempt, PDO $pdo): null
    {
        return $attempt->runWithDecision($pdo, static fn(): TransactionDecisionCommand => TransactionDecisionCommand::apply());
    }

    public function commandPayloadProperty(): string
    {
        return TransactionDecisionCommand::apply('payload')->payload;
    }
}
