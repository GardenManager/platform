<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Deletes a role of the tenant's own, and with it what its assignees may do through it. A role that is assigned to
 * someone needs $confirmed, by which the principal says it knows that they lose it.
 */
#[RequiresPermission('can_manage_roles', accessChange: true)]
final readonly class DeleteRoleCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $roleId,
        public bool $confirmed,
    ) {}
}
