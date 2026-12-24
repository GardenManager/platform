<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use GardenManager\Identity\Tenancy\Application\View\GroupsView;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A page of the groups of the tenant of the URL, with the opaque cursors of the next and the previous page, null at the
 * ends.
 */
#[ApiResource(
    shortName: 'Groups',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/groups',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            description: 'A page of the groups of the tenant in the order of their ids.',
            provider: GroupsProvider::class,
            parameters: [
                'cursor' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'The next or previous cursor of a page; the first page without it.',
                    required: false,
                ),
                'withoutRole' => new QueryParameter(
                    schema: ['type' => 'string', 'pattern' => '^[0-7][0-9A-HJKMNP-TV-Z]{25}$'],
                    description: 'The id of a role of the tenant: only the groups that it is not assigned to, for who manages roles.',
                    required: false,
                    constraints: [new Assert\NotBlank(allowNull: true), new Assert\Regex('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D')],
                ),
            ],
            extraProperties: ['problems' => [RoleNotFound::class], 'audit' => new RouteAudit(AuditClassification::StandardRead, 'identity.group', filters: ['withoutRole'])],
            name: 'groups',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class GroupsResource implements ReportsRead
{
    /** The name of the list in its cursors. */
    public const string LIST = 'groups';

    public const array NAME = ['type' => 'string', 'minLength' => 1, 'maxLength' => Group::MAX_NAME_LENGTH];
    public const array DESCRIPTION = ['type' => 'string', 'maxLength' => Group::MAX_DESCRIPTION_LENGTH];

    /**
     * @param list<GroupResource> $items
     */
    public function __construct(
        #[ApiProperty(required: true, schema: [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'tenantId' => ['type' => 'string'],
                    'name' => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                    'memberCount' => ['type' => 'integer'],
                ],
                'required' => ['id', 'tenantId', 'name', 'description', 'memberCount'],
            ],
        ])]
        public array $items,
        #[ApiProperty(required: true)]
        public ?string $next,
        #[ApiProperty(required: true)]
        public ?string $previous,
    ) {}

    public static function fromView(GroupsView $view): self
    {
        return new self(
            array_map(GroupResource::fromView(...), $view->items),
            null === $view->nextAfter ? null : IdCursor::after(self::LIST, $view->nextAfter),
            null === $view->previousBefore ? null : IdCursor::before(self::LIST, $view->previousBefore),
        );
    }

    public function readIds(): array
    {
        return array_map(static fn(GroupResource $group): Ulid => Ulid::fromString($group->id), $this->items);
    }
}
