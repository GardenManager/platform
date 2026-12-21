<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Fixture\Message;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;

/**
 * @implements Query<string>
 */
#[RequiresPermission('can_view_tenant')]
final readonly class ViewTenantQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
    ) {}
}
