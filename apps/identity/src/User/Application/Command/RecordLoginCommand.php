<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;

/**
 * Records in the audit log of the cell that the principal signed in; web sends it at each completed login.
 */
#[NoPermissionRequired(reason: 'A user reports only their own login, which the principal of the access token names.')]
final readonly class RecordLoginCommand implements Command
{
    public function __construct(
        public Principal $principal,
    ) {}
}
