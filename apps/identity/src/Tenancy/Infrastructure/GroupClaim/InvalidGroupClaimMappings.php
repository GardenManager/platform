<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\GroupClaim;

use InvalidArgumentException;

/**
 * GROUP_CLAIM_NAME or GROUP_CLAIM_MAPPINGS of the cell cannot be used.
 */
final class InvalidGroupClaimMappings extends InvalidArgumentException {}
