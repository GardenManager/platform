<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * A role of a tenant assigned to a member of the tenant or to a group of it, whose members then hold what the role
 * permits. It names the membership or the group, never both, each in columns of its own that the migration ties to the
 * tenant of the row.
 */
#[ORM\Entity]
#[ORM\Table(name: 'role_assignment')]
#[Audit\NotAudited(reason: 'The audit log records it as the grant and the revocation of the assignee relation of its role.')]
#[ORM\UniqueConstraint(name: 'role_assignment_role_membership', columns: ['tenant_id', 'role_id', 'membership_id'])]
#[ORM\UniqueConstraint(name: 'role_assignment_role_group', columns: ['tenant_id', 'role_id', 'group_id'])]
final class RoleAssignment
{
    /**
     * The members and groups that a role is assigned to at most, together.
     */
    public const int MAX_PER_ROLE = 1000;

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
        #[ORM\JoinColumn(name: 'role_id', referencedColumnName: 'id', nullable: false)]
        private Role $role,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'membership_tenant_id', referencedColumnName: 'tenant_id')]
        #[ORM\JoinColumn(name: 'membership_id', referencedColumnName: 'id')]
        private ?Membership $membership,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'group_tenant_id', referencedColumnName: 'tenant_id')]
        #[ORM\JoinColumn(name: 'group_id', referencedColumnName: 'id')]
        private ?Group $group,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $createdAt,
    ) {}

    public static function newId(): Ulid
    {
        return new Ulid();
    }

    public static function of(Tenant $tenant, Ulid $id, Role $role, Membership|Group $assignee, DateTimeImmutable $now): self
    {
        if (!$role->tenantId()->equals($tenant->tenantId()) || !$assignee->tenantId()->equals($tenant->tenantId())) {
            throw new InvalidArgumentException('A role is assigned to members and groups of its own tenant only.');
        }

        return new self($tenant, $id, $role, $assignee instanceof Membership ? $assignee : null, $assignee instanceof Group ? $assignee : null, $now);
    }

    public function tenantId(): Ulid
    {
        return $this->tenant->tenantId();
    }

    public function id(): Ulid
    {
        return $this->id;
    }

    public function role(): Role
    {
        return $this->role;
    }

    /**
     * The principal id of the member the role is assigned to, or null when it is assigned to a group.
     */
    public function userId(): ?Uuid
    {
        return $this->membership?->userId();
    }

    /**
     * The group the role is assigned to, or null when it is assigned to a member.
     */
    public function group(): ?Group
    {
        return $this->group;
    }

    /**
     * The principal id of the member or the id of the group, whichever the role is assigned to.
     */
    public function assignee(): Uuid|Ulid
    {
        return $this->membership?->userId() ?? $this->group?->id() ?? throw new LogicException('A role is assigned to a member or to a group.');
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
