<?php

declare(strict_types=1);

namespace ConsumerHarness\SafeMatchedMutation;

use RuntimeException;

/** Consumer-domain error for the catalog label's unique constraint. */
final class DuplicateCatalogLabel extends RuntimeException {}
