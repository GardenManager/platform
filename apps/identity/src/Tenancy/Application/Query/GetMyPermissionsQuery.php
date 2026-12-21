<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\MyPermissionsView;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;

/**
 * The permissions of the catalog that the principal holds on the tenant.
 *
 * @implements Query<MyPermissionsView>
 */
#[NoPermissionRequired(reason: 'A principal reads only the permissions it holds itself, which the principal of the message names.')]
final readonly class GetMyPermissionsQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
    ) {}
}
