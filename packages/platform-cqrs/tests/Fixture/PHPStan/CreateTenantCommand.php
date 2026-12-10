<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

#[RequiresPermission(permission: 'can_create_tenant', object: 'organization')]
final readonly class CreateTenantCommand implements Command
{
    public function __construct(public Principal $principal, public Ulid $organizationId) {}
}
