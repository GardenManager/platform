<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Query;

use GardenManager\Audit\AuditLog\Application\Dto\AuditPage;
use GardenManager\Audit\AuditLog\Application\View\AuditEntriesView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Uuid;

/**
 * A page of the audit log of the cell, by its namespace, newest first.
 *
 * @implements Query<AuditEntriesView>
 */
#[RequiresPermission('can_view_audit_log', object: 'cell')]
final readonly class ListCellAuditEntriesQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Uuid $cellId,
        public AuditPage $page = new AuditPage(),
    ) {}
}
