<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use GardenManager\Identity\Tenancy\Application\View\RoleAssigneesView;
use GardenManager\Identity\Tenancy\Application\View\RoleAssigneeView;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * A page of the members and groups that a role of the tenant of the URL is assigned to, with how many there are in all
 * and the opaque cursors of the next and the previous page, null at the ends.
 */
#[ApiResource(
    shortName: 'RoleAssignees',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/roles/{roleId}/assignees',
            uriVariables: ['tenantId', 'roleId'],
            requirements: ['tenantId' => Requirement::ULID, 'roleId' => Requirement::ULID],
            description: 'A page of the members and groups that a role is assigned to, in the order they were assigned it.',
            provider: RoleAssigneesProvider::class,
            parameters: [
                'cursor' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'The next or previous cursor of a page; the first page without it.',
                    required: false,
                ),
            ],
            extraProperties: ['problems' => [RoleNotFound::class], 'audit' => new RouteAudit(AuditClassification::SensitiveRead, 'identity.role-assignment')],
            name: 'role_assignees',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class RoleAssigneesResource implements ReportsRead
{
    /** The name of the list in its cursors. */
    public const string LIST = 'role-assignees';

    /**
     * @param list<array{userId: string|null, groupId: string|null, name: string|null, email: string|null}> $items
     */
    public function __construct(
        #[ApiProperty(required: true, schema: [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'userId' => ['type' => ['string', 'null'], 'format' => 'uuid', 'description' => 'The principal id of a member, null for a group.'],
                    'groupId' => ['type' => ['string', 'null'], 'description' => 'The id of a group, null for a member.'],
                    'name' => ['type' => ['string', 'null'], 'description' => 'The name of the group, or the one the provider last asserted of the member.'],
                    'email' => ['type' => ['string', 'null'], 'description' => 'The email the provider last asserted of a member, null for a group.'],
                ],
                'required' => ['userId', 'groupId', 'name', 'email'],
            ],
        ])]
        public array $items,
        #[ApiProperty(required: true, description: 'The members that the role is assigned to themselves, on every page.')]
        public int $memberCount,
        #[ApiProperty(required: true, description: 'The groups that the role is assigned to, on every page.')]
        public int $groupCount,
        #[ApiProperty(required: true)]
        public ?string $next,
        #[ApiProperty(required: true)]
        public ?string $previous,
    ) {}

    public static function fromView(RoleAssigneesView $view): self
    {
        return new self(
            array_map(static fn(RoleAssigneeView $assignee): array => [
                'userId' => $assignee->userId?->toRfc4122(),
                'groupId' => $assignee->groupId?->toBase32(),
                'name' => $assignee->name,
                'email' => $assignee->email,
            ], $view->items),
            $view->memberCount,
            $view->groupCount,
            null === $view->nextAfter ? null : IdCursor::after(self::LIST, $view->nextAfter),
            null === $view->previousBefore ? null : IdCursor::before(self::LIST, $view->previousBefore),
        );
    }

    public function readIds(): array
    {
        return array_map(static fn(array $assignee): AbstractUid => null !== $assignee['userId'] ? Uuid::fromString($assignee['userId']) : Ulid::fromString((string) $assignee['groupId']), $this->items);
    }
}
