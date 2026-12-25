<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Deletes a tenant of the cell for its operator, as DeleteTenantCommand does for an admin of the organization.
 */
#[RequiresPermission('can_manage_tenants', object: 'cell', accessChange: true)]
final readonly class DeleteAnyTenantCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Uuid $cellId,
        public Ulid $tenantId,
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $name,
    ) {}
}
