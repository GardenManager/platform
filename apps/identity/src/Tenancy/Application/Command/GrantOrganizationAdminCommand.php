<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Makes the user an admin of the organization, and so of every tenant of it, unless the user is one already.
 */
#[RequiresPermission('can_manage_admins', object: 'organization', accessChange: true)]
final readonly class GrantOrganizationAdminCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $organizationId,
        public Uuid $userId,
    ) {}
}
