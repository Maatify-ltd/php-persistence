<?php

declare(strict_types=1);

/** Validates the installed page read attempt signatures and receipt codes using production Composer autoload. */

use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\Criteria\PdoPaginationQueryDescriptor;
use Maatify\PhpPersistence\Pagination\DTO\PageReadSettlementDTO;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\PhpPersistence\Pagination\Enum\PageReadHostActionEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadPolicyEnum;
use Maatify\PhpPersistence\Pagination\Enum\PageReadScopeEnum;
use Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface;
use Maatify\PhpPersistence\Pagination\Exception\PaginationLifecycleException;
use Maatify\PhpPersistence\Pagination\Repository\PdoOneShotPageReadAttempt;
use Maatify\PhpPersistence\Pagination\Repository\PdoPageReadAttempt;

require __DIR__ . '/vendor/autoload.php';

$runParameters = [
    ['pdo', PDO::class],
    ['query', PdoPaginationQueryDescriptor::class],
    ['request', PageRequest::class],
    ['config', PaginationConfig::class],
    ['mapper', 'callable'],
];
$signatures = [
    [PdoPageReadAttempt::class, '__construct', '', [['policy', PageReadPolicyEnum::class, PageReadPolicyEnum::SnapshotRequired]]],
    [PdoPageReadAttempt::class, 'run', PageResultDTO::class, $runParameters],
    [PdoPageReadAttempt::class, 'settlement', '?' . PageReadSettlementDTO::class, []],
    [PdoOneShotPageReadAttempt::class, '__construct', '', [['policy', PageReadPolicyEnum::class, PageReadPolicyEnum::SnapshotRequired]]],
    [PdoOneShotPageReadAttempt::class, 'run', PageResultDTO::class, $runParameters],
    [PdoOneShotPageReadAttempt::class, 'settlement', '?' . PageReadSettlementDTO::class, []],
    [PageReadSettlementDTO::class, 'jsonSerialize', 'array', []],
];

foreach ($signatures as [$class, $name, $return, $parameters]) {
    $method = new ReflectionMethod($class, $name);
    $actual = array_map(static function (ReflectionParameter $parameter): array {
        $shape = [$parameter->getName(), (string) $parameter->getType()];
        if ($parameter->isDefaultValueAvailable()) {
            $shape[] = $parameter->getDefaultValue();
        }

        return $shape;
    }, $method->getParameters());

    if (! $method->isPublic() || $method->isStatic() || (string) $method->getReturnType() !== $return || $actual !== $parameters) {
        throw new RuntimeException('Unexpected installed page read signature: ' . $class . '::' . $name);
    }
}

if (array_column(PageReadScopeEnum::cases(), 'value') !== ['NOT_ADMITTED', 'OWNED', 'HOST_MANAGED']
    || array_column(PageReadHostActionEnum::cases(), 'value') !== ['NONE', 'RESOLVE_HOST_SCOPE', 'STOP_AND_RECONCILE_CONNECTION']
    || (new PdoPageReadAttempt())->settlement() !== null
    || (new PdoOneShotPageReadAttempt())->settlement() !== null
) {
    throw new RuntimeException('Unexpected installed page read receipt contract.');
}

// Installed deprecation scope: the marker is on the legacy class DocBlock only, not on the replacement, its methods or the legacy methods.
$legacy = new ReflectionClass(PdoPageReadAttempt::class);
$current = new ReflectionClass(PdoOneShotPageReadAttempt::class);
$marked = str_contains((string) $legacy->getDocComment(), '@deprecated')
    && ! str_contains((string) $current->getDocComment(), '@deprecated');
foreach ([$legacy, $current] as $class) {
    foreach (['__construct', 'run', 'settlement'] as $name) {
        $marked = $marked && ! str_contains((string) $class->getMethod($name)->getDocComment(), '@deprecated');
    }
}
if (! $marked) {
    throw new RuntimeException('Unexpected installed page read deprecation scope.');
}

// The legacy facade keeps its native refusals; the replacement refuses with a package exception, unconditionally on restoration.
foreach ([PdoPageReadAttempt::class => false, PdoOneShotPageReadAttempt::class => true] as $facade => $package) {
    $crafted = 'O:' . strlen($facade) . ':"' . $facade . '":0:{}';
    foreach ([static fn() => serialize(new $facade()), static fn() => unserialize($crafted)] as $operation) {
        $refusal = null;
        try {
            $operation();
        } catch (Throwable $caught) {
            $refusal = $caught;
        }
        $expected = $package
            ? $refusal instanceof PaginationLifecycleException && ! $refusal instanceof LogicException && $refusal instanceof PhpPersistenceExceptionInterface
            : $refusal !== null && $refusal::class === LogicException::class;
        if (! $expected) {
            throw new RuntimeException('Unexpected installed page read lifecycle refusal: ' . $facade);
        }
    }
    $engineError = null;
    try {
        (new $facade())->__construct();
    } catch (Error $caught) {
        $engineError = $caught;
    }
    if ($engineError === null) {
        // Published behavior: the promoted readonly policy cannot be initialized twice.
        throw new RuntimeException('A repeated constructor call must be an engine error: ' . $facade);
    }
}

echo "PAGE READ PUBLIC API OK\n";
