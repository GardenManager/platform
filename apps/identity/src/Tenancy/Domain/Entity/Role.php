<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleLocked;
use GardenManager\Identity\Tenancy\Domain\ValueObject\RoleChange;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

/**
 * A set of permissions of a tenant that the tenant assigns to users and groups: one of the default roles, which are
 * locked and take their permissions from DefaultRole, or a role the tenant named and gave permissions itself.
 */
#[ORM\Entity]
#[ORM\Table(name: 'role')]
#[Audit\Audited('identity.role')]
#[ORM\UniqueConstraint(name: 'role_tenant_name', columns: ['tenant_id', 'name'])]
#[ORM\UniqueConstraint(name: 'role_tenant_default_role', columns: ['tenant_id', 'default_role'])]
final class Role
{
    /**
     * A name shows something and has no control character, which PostgreSQL would cut or refuse.
     */
    public const string NAME = '/^\P{Cc}*[^\p{Z}\p{C}]\P{Cc}*$/uD';

    /**
     * @param list<string>|null $permissions
     */
    private function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'tenant_id', referencedColumnName: 'tenant_id')]
        private Tenant $tenant,
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $id,
        #[ORM\Column(type: Types::STRING, length: 32, nullable: true, enumType: DefaultRole::class)]
        private ?DefaultRole $defaultRole,
        #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
        private ?string $name,
        #[ORM\Column(type: Types::JSONB, nullable: true)]
        private ?array $permissions,
        #[ORM\Column(type: Types::INTEGER)]
        #[Audit\Exclude]
        private int $version,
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

    public static function default(Tenant $tenant, Ulid $id, DefaultRole $role, DateTimeImmutable $now): self
    {
        return new self($tenant, $id, $role, null, null, 1, $now, $now);
    }

    /**
     * @param list<RolePermission> $permissions
     */
    public static function custom(Tenant $tenant, Ulid $id, string $name, array $permissions, DateTimeImmutable $now): self
    {
        return new self($tenant, $id, null, $name, self::stored($permissions), 1, $now, $now);
    }

    /**
     * Gives the role another name and other permissions, each kept when it is null.
     *
     * @param list<RolePermission>|null $permissions
     *
     * @throws RoleLocked when the role is a default role
     */
    public function change(?string $name, ?array $permissions, DateTimeImmutable $now): RoleChange
    {
        $this->assertUnlocked();
        $before = $this->permissions();
        $after = null === $permissions ? $before : RolePermission::ordered($permissions);
        $name ??= $this->name;
        if ($name === $this->name && $after === $before) {
            return new RoleChange(false, [], []);
        }
        $this->name = $name;
        $this->permissions = self::stored($after);
        ++$this->version;
        $this->updatedAt = $now;

        return new RoleChange(true, self::without($after, $before), self::without($before, $after));
    }

    /**
     * @throws RoleLocked when the role is a default role
     */
    public function assertUnlocked(): void
    {
        if (null !== $this->defaultRole) {
            throw RoleLocked::of($this->tenantId(), $this->id, $this->defaultRole);
        }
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
     * The default role this is, or null for a role of the tenant's own.
     */
    public function defaultRole(): ?DefaultRole
    {
        return $this->defaultRole;
    }

    /**
     * The name the tenant gave the role, or null for a default role, whose name is a text of the client.
     */
    public function name(): ?string
    {
        return $this->name;
    }

    /**
     * @return list<RolePermission> in the order of the catalog
     */
    public function permissions(): array
    {
        return $this->defaultRole?->permissions() ?? array_map(RolePermission::from(...), $this->permissions ?? []);
    }

    /**
     * Grows with every change, from 1.
     */
    public function version(): int
    {
        return $this->version;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @param list<RolePermission> $permissions
     *
     * @return list<string>
     */
    private static function stored(array $permissions): array
    {
        return array_column(RolePermission::ordered($permissions), 'value');
    }

    /**
     * @param list<RolePermission> $permissions
     * @param list<RolePermission> $others
     *
     * @return list<RolePermission>
     */
    private static function without(array $permissions, array $others): array
    {
        return array_values(array_filter($permissions, static fn(RolePermission $permission): bool => !in_array($permission, $others, true)));
    }
}
