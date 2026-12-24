<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Uuid;

/**
 * Makes the authorization tuples of the cell, by its namespace, what the row of its bootstrap grants, outside every tenant.
 */
#[NoPermissionRequired(reason: 'The projector and the reconcile of identity repeat in OpenFGA what the bootstrap of the cell grants, which no principal decides.')]
final readonly class SyncCellAccessCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Uuid $cellId,
    ) {}
}
