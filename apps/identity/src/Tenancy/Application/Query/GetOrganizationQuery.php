<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\OrganizationView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;

/**
 * @implements Query<OrganizationView>
 */
#[RequiresPermission('can_view_organization', object: 'organization')]
final readonly class GetOrganizationQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $organizationId,
    ) {}
}
