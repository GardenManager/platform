<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use GardenManager\Identity\Tenancy\Application\View\RolesView;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A page of the roles of the tenant of the URL, with the opaque cursors of the next and the previous page, null at the
 * ends.
 */
#[ApiResource(
    shortName: 'Roles',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/roles',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            description: 'A page of the roles of the tenant in the order of their ids, the default roles first.',
            provider: RolesProvider::class,
            parameters: [
                'cursor' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'The next or previous cursor of a page; the first page without it.',
                    required: false,
                ),
                'unassignedToMember' => new QueryParameter(
                    schema: ['type' => 'string', 'format' => 'uuid'],
                    description: 'The principal id of a member of the tenant: only the roles that are not assigned to the member itself.',
                    required: false,
                    constraints: [new Assert\NotBlank(allowNull: true), new Assert\Uuid()],
                ),
                'unassignedToGroup' => new QueryParameter(
                    schema: ['type' => 'string', 'pattern' => '^[0-7][0-9A-HJKMNP-TV-Z]{25}$'],
                    description: 'The id of a group of the tenant: only the roles that are not assigned to it.',
                    required: false,
                    constraints: [new Assert\NotBlank(allowNull: true), new Assert\Regex('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D')],
                ),
            ],
            extraProperties: ['problems' => [MembershipNotFound::class, GroupNotFound::class], 'audit' => new RouteAudit(AuditClassification::StandardRead, 'identity.role', filters: ['unassignedToMember', 'unassignedToGroup'])],
            name: 'roles',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class RolesResource implements ReportsRead
{
    /** The name of the list in its cursors. */
    public const string LIST = 'roles';

    public const array DEFAULT_ROLE = ['type' => ['string', 'null'], 'enum' => [
        DefaultRole::Administrator->value,
        DefaultRole::Auditor->value,
        null,
    ]];
    public const array NAME = ['type' => 'string', 'minLength' => 1, 'maxLength' => 255];
    public const array PERMISSIONS = [
        'type' => 'array',
        'items' => ['type' => 'string', 'enum' => [
            RolePermission::ManageMembers->value,
            RolePermission::ManageGroups->value,
            RolePermission::ManageRoles->value,
            RolePermission::ViewAuditLog->value,
        ]],
        'uniqueItems' => true,
    ];

    /**
     * @param list<RoleResource> $items
     */
    public function __construct(
        #[ApiProperty(required: true, schema: [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'tenantId' => ['type' => 'string'],
                    'name' => ['type' => ['string', 'null']],
                    'defaultRole' => self::DEFAULT_ROLE,
                    'permissions' => self::PERMISSIONS,
                ],
                'required' => ['id', 'tenantId', 'name', 'defaultRole', 'permissions'],
            ],
        ])]
        public array $items,
        #[ApiProperty(required: true)]
        public ?string $next,
        #[ApiProperty(required: true)]
        public ?string $previous,
    ) {}

    public static function fromView(RolesView $view): self
    {
        return new self(
            array_map(RoleResource::fromView(...), $view->items),
            null === $view->nextAfter ? null : IdCursor::after(self::LIST, $view->nextAfter),
            null === $view->previousBefore ? null : IdCursor::before(self::LIST, $view->previousBefore),
        );
    }

    public function readIds(): array
    {
        return array_map(static fn(RoleResource $role): Ulid => Ulid::fromString($role->id), $this->items);
    }
}
