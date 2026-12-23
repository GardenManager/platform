<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Identity\Tenancy\Domain\Enum\GroupMemberOrigin;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupFull;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

/**
 * Members of a tenant that the tenant treats as one, such as to assign them a role. Whoever changes its members holds
 * the lock of its row, which keeps their number.
 */
#[ORM\Entity]
#[ORM\Table(name: 'tenant_group')]
#[Audit\Audited('identity.group')]
#[ORM\UniqueConstraint(name: 'tenant_group_tenant_name', columns: ['tenant_id', 'name'])]
final class Group
{
    /**
     * A name shows something and has no control character.
     */
    public const string NAME = Role::NAME;

    /**
     * A description may have more than one line, and no other control character.
     */
    public const string DESCRIPTION = '/^(?:\P{Cc}|[\t\r\n])*$/uD';

    public const int MAX_NAME_LENGTH = 255;
    public const int MAX_DESCRIPTION_LENGTH = 1000;
    public const int MAX_MEMBERS = 1000;

    private function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'tenant_id', referencedColumnName: 'tenant_id')]
        private Tenant $tenant,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $id,
        #[ORM\Column(type: Types::STRING, length: self::MAX_NAME_LENGTH)]
        private string $name,
        #[ORM\Column(type: Types::STRING, length: self::MAX_DESCRIPTION_LENGTH)]
        #[Audit\Mask]
        private string $description,
        #[ORM\Column(type: Types::INTEGER)]
        #[Audit\Exclude]
        private int $memberCount,
        #[ORM\Column(type: Types::INTEGER)]
        #[Audit\Exclude]
        private int $version,
        #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
        #[Audit\Exclude]
        private int $revision,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $createdAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        #[Audit\Exclude]
        private DateTimeImmutable $updatedAt,
    ) {}

    public static function newId(): Ulid
    {
        return new Ulid();
    }

    /**
     * @param string $description empty for none
     */
    public static function create(Tenant $tenant, Ulid $id, string $name, string $description, DateTimeImmutable $now): self
    {
        return new self($tenant, $id, $name, $description, 0, 1, 1, $now, $now);
    }

    /**
     * Gives the group another name and description, each kept when it is null.
     *
     * @return bool whether the group changed
     */
    public function change(?string $name, ?string $description, DateTimeImmutable $now): bool
    {
        $name ??= $this->name;
        $description ??= $this->description;
        if ($name === $this->name && $description === $this->description) {
            return false;
        }

        $this->name = $name;
        $this->description = $description;
        ++$this->revision;
        $this->touch($now);

        return true;
    }

    /**
     * Takes a member of the tenant of the group in.
     *
     * @throws GroupFull
     */
    public function admit(Ulid $id, Membership $membership, GroupMemberOrigin $origin, DateTimeImmutable $now): GroupMember
    {
        if ($this->memberCount >= self::MAX_MEMBERS) {
            throw GroupFull::of($this->tenantId(), $this->id);
        }
        $member = GroupMember::of($this->tenant, $id, $this, $membership, $origin, $now);
        ++$this->memberCount;
        $this->touch($now);

        return $member;
    }

    /**
     * Counts a member that leaves the group.
     */
    public function dismiss(DateTimeImmutable $now): void
    {
        --$this->memberCount;
        $this->touch($now);
    }

    public function tenantId(): Ulid
    {
        return $this->tenant->tenantId();
    }

    public function id(): Ulid
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * What the group is for, empty when nobody said.
     */
    public function description(): string
    {
        return $this->description;
    }

    public function memberCount(): int
    {
        return $this->memberCount;
    }

    /**
     * Grows with every change of the group or of its members, from 1.
     */
    public function version(): int
    {
        return $this->version;
    }

    /**
     * Grows with every change of the name or the description, from 1, and not with the members.
     */
    public function revision(): int
    {
        return $this->revision;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function touch(DateTimeImmutable $now): void
    {
        ++$this->version;
        $this->updatedAt = $now;
    }
}
