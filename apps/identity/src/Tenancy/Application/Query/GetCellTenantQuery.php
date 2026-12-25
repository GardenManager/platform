<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\TenantView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * A tenant of the cell in whatever status, for its operator, inside the tenant.
 *
 * @implements Query<TenantView>
 */
#[RequiresPermission('can_manage_tenants', object: 'cell')]
final readonly class GetCellTenantQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Uuid $cellId,
        public Ulid $tenantId,
    ) {}
}
