<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Uuid;

#[NoPermissionRequired(reason: 'Only the local bootstrap job may initialize a cell with no operator.')]
final readonly class IssueBootstrapTokenCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Uuid $cellNamespace,
        public string $tokenHash,
        public bool $reissue,
    ) {}
}
