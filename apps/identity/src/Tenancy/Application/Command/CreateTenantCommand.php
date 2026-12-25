<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Creates a tenant of the organization, which a workflow then provisions.
 */
#[RequiresPermission('can_create_tenant', object: 'organization', accessChange: true)]
final readonly class CreateTenantCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $organizationId,
        public Ulid $tenantId,
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $name,
    ) {}
}
