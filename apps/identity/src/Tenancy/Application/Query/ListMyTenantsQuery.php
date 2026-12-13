<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\MyTenantsView;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;

/**
 * A page of the tenants in which the principal has a membership, in the order of their ids: the first page, the page
 * after the tenant $after or the page before the tenant $before.
 *
 * @implements Query<MyTenantsView>
 */
#[NoPermissionRequired(reason: 'A principal lists only the tenants of its own memberships, which the principal of the message names.')]
final readonly class ListMyTenantsQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public ?Ulid $after = null,
        public ?Ulid $before = null,
    ) {
        if (null !== $after && null !== $before) {
            throw new InvalidArgumentException('A page of the tenants starts after a tenant or ends before one, not both.');
        }
    }
}
