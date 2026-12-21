<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;

#[RequiresPermission('can_view_tenant', accessChange: true)]
final readonly class AccessChangeQuery implements Query
{
    public function __construct(public Principal $principal, public Ulid $tenantId) {}
}
