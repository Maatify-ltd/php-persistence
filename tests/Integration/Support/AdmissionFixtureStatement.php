<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Integration\Support;

use PDOStatement;

/** A configured statement class with no custom driver behaviour. */
final class AdmissionFixtureStatement extends PDOStatement {}
