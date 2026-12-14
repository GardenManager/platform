<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;

#[NoPermissionRequired(reason: 'A valid one-time bootstrap token authorizes the first operator grant.')]
final readonly class RedeemBootstrapTokenCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public string $tokenHash,
    ) {}
}
