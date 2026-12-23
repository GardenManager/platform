<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Deletes a group, and with it what its members may do through it. A group that has members or holds a role
 * needs $confirmed, by which the principal says it knows what goes along.
 */
#[RequiresPermission('can_manage_groups', accessChange: true)]
final readonly class DeleteGroupCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $groupId,
        public bool $confirmed,
    ) {}
}
