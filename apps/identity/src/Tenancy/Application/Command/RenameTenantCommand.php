<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Gives the tenant another name.
 */
#[RequiresPermission('can_manage_tenant')]
final readonly class RenameTenantCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public int $expectedVersion,
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $name,
    ) {}
}
