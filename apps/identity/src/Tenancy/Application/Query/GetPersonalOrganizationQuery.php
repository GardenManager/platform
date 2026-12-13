<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\OrganizationView;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;

/**
 * The personal organization of the principal, a 404 problem when it has none.
 *
 * @implements Query<OrganizationView>
 */
#[NoPermissionRequired(reason: 'A principal reads only its own personal organization, which the principal of the message names.')]
final readonly class GetPersonalOrganizationQuery implements Query
{
    public function __construct(
        public Principal $principal,
    ) {}
}
