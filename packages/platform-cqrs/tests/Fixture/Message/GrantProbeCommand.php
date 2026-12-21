<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\Message;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

#[RequiresPermission('can_grant_probe', accessChange: true)]
final readonly class GrantProbeCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
    ) {}
}
