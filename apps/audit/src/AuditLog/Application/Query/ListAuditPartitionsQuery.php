<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Query;

use GardenManager\Audit\AuditLog\Application\View\AuditPartitionsView;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;

/**
 * The months that have a partition of each audit log, and whether the connection may change them.
 *
 * @implements Query<AuditPartitionsView>
 */
#[NoPermissionRequired(reason: 'The partitions are no data of a tenant; only the partition job and the replay of the dead letters ask for them.')]
final readonly class ListAuditPartitionsQuery implements Query
{
    public function __construct(
        public Principal $principal,
    ) {}
}
