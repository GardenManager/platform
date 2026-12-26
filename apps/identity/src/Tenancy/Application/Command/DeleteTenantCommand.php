<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Deletes a tenant of the organization inside the tenant, which $name confirms: its users are refused from the commit on, and
 * a workflow then removes it. For a tenant that is being deleted already another run takes the place of the one that did
 * not end.
 */
#[RequiresPermission('can_delete_tenants', object: 'organization', accessChange: true)]
final readonly class DeleteTenantCommand implements Command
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
