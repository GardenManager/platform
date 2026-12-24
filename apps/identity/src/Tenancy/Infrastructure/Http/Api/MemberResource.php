<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use GardenManager\Identity\Tenancy\Application\TenantPermissionCatalog;
use GardenManager\Identity\Tenancy\Application\View\HeldPermissionView;
use GardenManager\Identity\Tenancy\Application\View\HeldRoleView;
use GardenManager\Identity\Tenancy\Application\View\MemberGroupView;
use GardenManager\Identity\Tenancy\Application\View\PermissionSourceView;
use GardenManager\Identity\Tenancy\Application\View\TenantMemberAccessView;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\OwnerRemovalNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantLastOwner;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

/**
 * A member of the tenant of the URL with the groups it is in, the roles it holds and its permissions with the source of
 * each.
 */
#[ApiResource(
    shortName: 'Member',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/members/{userId}',
            uriVariables: ['tenantId', 'userId'],
            requirements: ['tenantId' => Requirement::ULID, 'userId' => Requirement::UUID],
            description: 'A member of the tenant, by the principal id, with the groups it is in, the roles and the permissions it holds and where each comes from, for who manages members, groups or roles.',
            provider: MemberProvider::class,
            extraProperties: ['problems' => [MembershipNotFound::class], 'audit' => new RouteAudit(AuditClassification::SensitiveRead, 'identity.user', id: 'userId')],
            name: 'member',
        ),
        new Delete(
            uriTemplate: '/tenants/{tenantId}/members/{userId}',
            uriVariables: ['tenantId', 'userId'],
            requirements: ['tenantId' => Requirement::ULID, 'userId' => Requirement::UUID],
            description: 'Removes a member from the tenant.',
            openapi: new Operation(
                summary: 'Remove a member from the tenant.',
                description: 'The user, by the principal id, leaves every group of the tenant, loses every role in it and is refused at their next request of the tenant, unless they administer its organization; the open invitation for the address of their account is revoked. An owner is removed only by an owner of the tenant or an admin of its organization, and the last owner stays. The caller may remove themselves.',
                responses: [
                    204 => new Response('The user is no member of the tenant.'),
                ],
            ),
            output: false,
            read: false,
            processor: RemoveMemberProcessor::class,
            extraProperties: ['problems' => [MembershipNotFound::class, OwnerRemovalNotAllowed::class, TenantLastOwner::class], 'audit' => AuditClassification::Write],
            name: 'remove_member',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class MemberResource implements ReportsRead
{
    public const array GROUP = [
        'type' => ['object', 'null'],
        'description' => 'The group through which the member holds the role, null for a role assigned to the member itself.',
        'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string']],
        'required' => ['id', 'name'],
    ];

    /**
     * @param list<array{id: string, name: string}>|null $groups
     * @param list<array{role: array{id: string, name: string|null, defaultRole: string|null}, group: array{id: string, name: string}|null}>                                                                                 $roles
     * @param list<array{permission: string, sources: list<array{type: string, role: array{id: string, name: string|null, defaultRole: string|null}|null, group: array{id: string, name: string}|null}>}> $permissions
     */
    public function __construct(
        #[ApiProperty(required: true, description: 'The principal id of the user.', schema: ['type' => 'string', 'format' => 'uuid'])]
        public string $userId,
        #[ApiProperty(required: true, description: 'The name the provider last asserted.')]
        public ?string $displayName,
        #[ApiProperty(required: true, description: 'The email the provider last asserted.', schema: ['type' => ['string', 'null']])]
        public ?string $email,
        #[ApiProperty(required: true, description: 'The role of the membership.', schema: ['type' => 'string', 'enum' => [MembershipRole::Owner->value, MembershipRole::Member->value]])]
        public string $role,
        #[ApiProperty(required: true, description: 'The groups the member is in, null for a caller who manages neither the members nor the groups.', schema: [
            'type' => ['array', 'null'],
            'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string']], 'required' => ['id', 'name']],
        ])]
        public ?array $groups,
        #[ApiProperty(required: true, description: 'The roles the member holds, in the order they were assigned; a role is there once for each way the member holds it.', schema: [
            'type' => 'array',
            'items' => ['type' => 'object', 'properties' => ['role' => GroupRolesResource::ROLE, 'group' => self::GROUP], 'required' => ['role', 'group']],
        ])]
        public array $roles,
        #[ApiProperty(required: true, description: 'The permissions the member holds, in the order of the catalog, each with every source of it.', schema: [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'permission' => ['type' => 'string', 'enum' => TenantPermissionCatalog::PERMISSIONS],
                    'sources' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'type' => [
                                    'type' => 'string',
                                    'description' => 'The membership of the tenant, its ownership, the administration of its organization, or a role.',
                                    'enum' => [PermissionSourceView::MEMBER, PermissionSourceView::OWNER, PermissionSourceView::ORGANIZATION_ADMIN, PermissionSourceView::ROLE],
                                ],
                                'role' => ['type' => ['object', 'null'], 'description' => 'The role of a source of the type role, else null.'] + GroupRolesResource::ROLE,
                                'group' => self::GROUP,
                            ],
                            'required' => ['type', 'role', 'group'],
                        ],
                    ],
                ],
                'required' => ['permission', 'sources'],
            ],
        ])]
        public array $permissions,
    ) {}

    public static function fromView(TenantMemberAccessView $view): self
    {
        return new self(
            $view->member->userId->toRfc4122(),
            $view->member->displayName,
            $view->member->email,
            $view->member->role,
            null === $view->groups ? null : array_map(static fn(MemberGroupView $group): array => ['id' => (string) $group->id, 'name' => $group->name], $view->groups),
            array_map(static fn(HeldRoleView $held): array => ['role' => GroupRolesResource::role($held->role), 'group' => self::group($held)], $view->roles),
            array_map(static fn(HeldPermissionView $held): array => [
                'permission' => $held->permission,
                'sources' => array_map(static fn(PermissionSourceView $source): array => [
                    'type' => $source->type,
                    'role' => null === $source->role ? null : GroupRolesResource::role($source->role->role),
                    'group' => null === $source->role ? null : self::group($source->role),
                ], $held->sources),
            ], $view->permissions),
        );
    }

    /**
     * @return array{id: string, name: string}|null
     */
    private static function group(HeldRoleView $held): ?array
    {
        return null === $held->groupId || null === $held->groupName ? null : ['id' => (string) $held->groupId, 'name' => $held->groupName];
    }

    public function readIds(): array
    {
        return [Uuid::fromString($this->userId)];
    }
}
