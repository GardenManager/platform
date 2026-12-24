<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use GardenManager\Identity\Tenancy\Application\View\AssignedRoleView;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Ulid;

/**
 * The roles that are assigned to a group of the tenant of the URL.
 */
#[ApiResource(
    shortName: 'GroupRoles',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/groups/{groupId}/roles',
            uriVariables: ['tenantId', 'groupId'],
            requirements: ['tenantId' => Requirement::ULID, 'groupId' => Requirement::ULID],
            description: 'Every role that is assigned to a group, in the order they were assigned.',
            provider: GroupRolesProvider::class,
            extraProperties: ['problems' => [GroupNotFound::class], 'audit' => new RouteAudit(AuditClassification::StandardRead, 'identity.role')],
            name: 'group_roles',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class GroupRolesResource implements ReportsRead
{
    public const array ROLE = [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string'],
            'name' => ['type' => ['string', 'null'], 'description' => 'The name the tenant gave the role, null for a default role.'],
            'defaultRole' => RolesResource::DEFAULT_ROLE,
        ],
        'required' => ['id', 'name', 'defaultRole'],
    ];

    /**
     * @param list<array{id: string, name: string|null, defaultRole: string|null}> $roles
     */
    public function __construct(
        #[ApiProperty(required: true, schema: ['type' => 'array', 'items' => self::ROLE])]
        public array $roles,
    ) {}

    /**
     * @param list<AssignedRoleView> $roles
     */
    public static function fromViews(array $roles): self
    {
        return new self(array_map(self::role(...), $roles));
    }

    /**
     * @return array{id: string, name: string|null, defaultRole: string|null}
     */
    public static function role(AssignedRoleView $role): array
    {
        return ['id' => (string) $role->id, 'name' => $role->name, 'defaultRole' => $role->defaultRole];
    }

    public function readIds(): array
    {
        return array_map(static fn(array $role): Ulid => Ulid::fromString($role['id']), $this->roles);
    }
}
