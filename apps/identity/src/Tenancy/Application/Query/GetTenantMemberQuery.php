<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\TenantMemberAccessView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * A member of the tenant with the roles it holds and its permissions with the source of each, read from the rows. It is
 * a sensitive read.
 *
 * @implements Query<TenantMemberAccessView>
 */
#[RequiresPermission('can_view_members')]
final readonly class GetTenantMemberQuery implements Query
{
    /**
     * @param Uuid $userId the principal id of the member
     */
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Uuid $userId,
    ) {}
}
