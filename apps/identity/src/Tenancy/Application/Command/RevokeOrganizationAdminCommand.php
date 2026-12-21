<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Takes the admin of the organization away from the user, and with it the tenants of the organization that the user
 * holds no membership of, while another admin remains.
 */
#[RequiresPermission('can_manage_admins', object: 'organization', accessChange: true)]
final readonly class RevokeOrganizationAdminCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $organizationId,
        public Uuid $userId,
    ) {}
}
