<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Log;

use GardenManager\Platform\Observability\Log\TenantIdSource;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * The tenant of the TenantContext as the log lines name it: the ULID of the URL.
 */
final readonly class ContextTenantId implements TenantIdSource
{
    public function __construct(
        private TenantContext $context,
    ) {}

    public function tenantId(): ?string
    {
        return $this->context->current()?->toString();
    }
}
