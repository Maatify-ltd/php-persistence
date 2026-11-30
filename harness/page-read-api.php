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
) {
    throw new RuntimeException('Unexpected installed page read receipt contract.');
}

echo "PAGE READ PUBLIC API OK\n";
