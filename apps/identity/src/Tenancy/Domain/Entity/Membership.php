<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * A user in a tenant. Its row is tenant data that its own user also sees outside any tenant.
 */
#[ORM\Entity]
#[ORM\Table(name: 'membership')]
#[Audit\Audited('identity.membership')]
#[ORM\UniqueConstraint(name: 'membership_tenant_user', columns: ['tenant_id', 'user_id'])]
#[ORM\Index(name: 'membership_user', columns: ['user_id'])]
final class Membership
{
    private function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'tenant_id', referencedColumnName: 'tenant_id')]
        private Tenant $tenant,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $id,
        #[ORM\Column(type: 'uuid')]
        private Uuid $userId,
        #[ORM\Column(type: Types::STRING, length: 16, enumType: MembershipRole::class)]
        private MembershipRole $role,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $createdAt,
    ) {}

    public static function newId(): Ulid
    {
        return new Ulid();
    }

    /**
     * The membership of the user who created the tenant.
     */
    public static function owner(Tenant $tenant, Ulid $id, Uuid $userId, DateTimeImmutable $now): self
    {
        return new self($tenant, $id, $userId, MembershipRole::Owner, $now);
    }

    /**
     * A membership without a permission of the tenant beyond entering it.
     */
    public static function member(Tenant $tenant, Ulid $id, Uuid $userId, DateTimeImmutable $now): self
    {
        return new self($tenant, $id, $userId, MembershipRole::Member, $now);
    }

    public function tenantId(): Ulid
    {
        return $this->tenant->tenantId();
    }

    public function id(): Ulid
    {
        return $this->id;
    }

    /**
     * The principal id of the user.
     */
    public function userId(): Uuid
    {
        return $this->userId;
    }

    public function role(): MembershipRole
    {
        return $this->role;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
