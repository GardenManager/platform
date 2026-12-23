<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Identity\Tenancy\Domain\Enum\GroupMemberOrigin;
use GardenManager\Platform\Audit\Attribute as Audit;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * A member of a tenant in a group of it. It names the membership, so nobody without one is in a group.
 */
#[ORM\Entity]
#[ORM\Table(name: 'group_member')]
#[Audit\NotAudited(reason: 'The audit log records it as the grant and the revocation of the member relation of its group.')]
#[ORM\UniqueConstraint(name: 'group_member_group_membership', columns: ['tenant_id', 'group_id', 'membership_id'])]
final class GroupMember
{
    private function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'tenant_id', referencedColumnName: 'tenant_id')]
        private Tenant $tenant,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $id,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'tenant_id', referencedColumnName: 'tenant_id', nullable: false)]
        #[ORM\JoinColumn(name: 'group_id', referencedColumnName: 'id', nullable: false)]
        private Group $group,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'tenant_id', referencedColumnName: 'tenant_id', nullable: false)]
        #[ORM\JoinColumn(name: 'membership_id', referencedColumnName: 'id', nullable: false)]
        private Membership $membership,
        #[ORM\Column(type: Types::STRING, length: 16, enumType: GroupMemberOrigin::class, options: ['default' => GroupMemberOrigin::Manual->value])]
        private GroupMemberOrigin $origin,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $createdAt,
    ) {}

    public static function newId(): Ulid
    {
        return new Ulid();
    }

    /**
     * The member that Group::admit() takes in.
     */
    public static function of(Tenant $tenant, Ulid $id, Group $group, Membership $membership, GroupMemberOrigin $origin, DateTimeImmutable $now): self
    {
        if (!$group->tenantId()->equals($tenant->tenantId()) || !$membership->tenantId()->equals($tenant->tenantId())) {
            throw new InvalidArgumentException('A group takes in members of its own tenant only.');
        }

        return new self($tenant, $id, $group, $membership, $origin, $now);
    }

    public function tenantId(): Ulid
    {
        return $this->tenant->tenantId();
    }

    public function id(): Ulid
    {
        return $this->id;
    }

    public function group(): Group
    {
        return $this->group;
    }

    /**
     * The principal id of the user.
     */
    public function userId(): Uuid
    {
        return $this->membership->userId();
    }

    public function origin(): GroupMemberOrigin
    {
        return $this->origin;
    }

    /**
     * Makes the member one that was added by hand, whom a group claim takes out no more.
     *
     * @return bool whether the origin changed
     */
    public function keepByHand(): bool
    {
        if (GroupMemberOrigin::Manual === $this->origin) {
            return false;
        }
        $this->origin = GroupMemberOrigin::Manual;

        return true;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
