<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Authorization;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * A change of the members of a tenant, which the probe of the permission checker dispatches and nothing handles.
 */
#[RequiresPermission('can_manage_members', accessChange: true)]
final readonly class ManageMembersProbeCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
    ) {}
}
