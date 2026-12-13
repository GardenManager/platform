<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence;

use GardenManager\Platform\Tenancy\TenantContext;

/**
 * app.tenant_id: the tenant of the context in the RFC 4122 form, in which a ULID column holds it, or '' outside a tenant.
 */
final readonly class TenantIdSetting implements TransactionSetting
{
    public const string NAME = 'app.tenant_id';

    public function __construct(
        private TenantContext $context,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function value(): string
    {
        return $this->context->current()?->toRfc4122() ?? '';
    }
}
