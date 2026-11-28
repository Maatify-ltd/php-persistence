<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Support;

use PDO;

/** A user-defined PDO class with no overridden driver operations. */
final class AdmissionFixtureConnection extends PDO {}
