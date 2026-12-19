<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Example\Domain\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

/**
 * Tenant data: its key starts with the tenant, as every key and unique constraint of a tenant table does. Its optional
 * parent, another example of its tenant, has join columns of its own, which the migration ties to the tenant of the
 * row. Every command that creates, changes or deletes one records an audit event of its tenant.
 */
#[ORM\Entity]
#[ORM\Table(name: 'example')]
#[Audit\Audited('skeleton.example')]
final class Example
{
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'parent_tenant_id', referencedColumnName: 'tenant_id')]
    #[ORM\JoinColumn(name: 'parent_id', referencedColumnName: 'id')]
    private ?self $parent = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $tenantId,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $id,
        #[ORM\Column(type: Types::STRING, length: 255)]
        private string $name,
    ) {}

    public static function newId(): Ulid
    {
        return new Ulid();
    }

    public function id(): Ulid
    {
        return $this->id;
    }

    public function tenantId(): Ulid
    {
        return $this->tenantId;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function parent(): ?self
    {
        return $this->parent;
    }

    public function changeParent(?self $parent): void
    {
        $this->parent = $parent;
    }
}
