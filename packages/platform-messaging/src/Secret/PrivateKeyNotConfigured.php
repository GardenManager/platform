<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Secret;

use GardenManager\Platform\Messaging\Consumer\TransientFailure;
use RuntimeException;

/**
 * The service has no usable private key: a consumer keeps its commands and tries again.
 */
final class PrivateKeyNotConfigured extends RuntimeException implements TransientFailure {}
