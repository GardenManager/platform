<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Creates a role of the tenant's own, assigned to nobody.
 */
#[RequiresPermission('can_manage_roles', accessChange: true)]
final readonly class CreateRoleCommand implements Command
{
    /**
     * @param list<string> $permissions of the catalog of RolePermission
     */
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $roleId,
        #[Assert\Sequentially([new Assert\NotBlank(normalizer: 'trim'), new Assert\Length(max: 255), new Assert\Regex(Role::NAME)])]
        public string $name,
        #[Assert\Unique]
        #[Assert\All([new Assert\NotNull(), new Assert\Choice(callback: [RolePermission::class, 'values'])])]
        public array $permissions,
    ) {}
}
