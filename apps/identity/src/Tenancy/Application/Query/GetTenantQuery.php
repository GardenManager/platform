<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\TenantView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;

/**
 * @implements Query<TenantView>
 */
#[RequiresPermission('can_view_tenant')]
final readonly class GetTenantQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
    ) {}
}
