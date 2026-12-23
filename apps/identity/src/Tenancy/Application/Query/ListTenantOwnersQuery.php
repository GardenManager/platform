<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\TenantMemberView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;

/**
 * Every owner of the tenant, in the order they joined it, for who decides who owns it.
 *
 * @implements Query<list<TenantMemberView>>
 */
#[RequiresPermission('can_manage_tenant')]
final readonly class ListTenantOwnersQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
    ) {}
}
