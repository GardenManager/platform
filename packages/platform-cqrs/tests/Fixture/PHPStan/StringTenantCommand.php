<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;

#[RequiresPermission('can_manage_members')]
final readonly class StringTenantCommand implements Command
{
    public function __construct(public Principal $principal, public string $tenantId) {}
}
