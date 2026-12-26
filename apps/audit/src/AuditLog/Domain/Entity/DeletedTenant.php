<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

/**
 * A tenant that was deleted, whose audit log stays until its retention ends and shows to the operator of the cell alone.
 */
#[ORM\Entity]
#[ORM\Table(name: 'deleted_tenant')]
#[ORM\UniqueConstraint(name: 'deleted_tenant_tenant', columns: ['tenant_id'])]
#[Audit\NotAudited(reason: 'The deletion of the tenant is an entry of its audit log already.')]
final class DeletedTenant
{
    private function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $tenantId,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $id,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $deletedAt,
    ) {}

    public static function of(Ulid $tenantId, DateTimeImmutable $now): self
    {
        return new self($tenantId, new Ulid(), $now);
    }

    public function tenantId(): Ulid
    {
        return $this->tenantId;
    }

    public function id(): Ulid
    {
        return $this->id;
    }

    public function deletedAt(): DateTimeImmutable
    {
        return $this->deletedAt;
    }
}
