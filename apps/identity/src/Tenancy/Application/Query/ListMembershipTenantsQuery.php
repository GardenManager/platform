<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;

/**
 * Every tenant of which the principal is a member, in the order of their ids; one of an organization that the principal
 * only administers is none of them. It runs outside every tenant.
 *
 * @implements Query<list<Ulid>>
 */
#[NoPermissionRequired(reason: 'A user reads only the memberships of their own, which the principal of the access token names.')]
final readonly class ListMembershipTenantsQuery implements Query
{
    public function __construct(
        public Principal $principal,
    ) {}
}
