<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use GardenManager\Identity\Tenancy\Application\View\GroupMembersView;
use GardenManager\Identity\Tenancy\Application\View\GroupMemberView;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

/**
 * A page of the members of a group of the tenant of the URL, with the opaque cursors of the next and the previous page,
 * null at the ends.
 */
#[ApiResource(
    shortName: 'GroupMembers',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/groups/{groupId}/members',
            uriVariables: ['tenantId', 'groupId'],
            requirements: ['tenantId' => Requirement::ULID, 'groupId' => Requirement::ULID],
            description: 'A page of the members of a group in the order they joined it.',
            provider: GroupMembersProvider::class,
            parameters: [
                'cursor' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'The next or previous cursor of a page; the first page without it.',
                    required: false,
                ),
            ],
            extraProperties: ['problems' => [GroupNotFound::class], 'audit' => new RouteAudit(AuditClassification::SensitiveRead, 'identity.user')],
            name: 'group_members',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class GroupMembersResource implements ReportsRead
{
    /** The name of the list in its cursors. */
    public const string LIST = 'group-members';

    /**
     * @param list<array{userId: string, displayName: string|null, email: string|null, origin: string}> $items
     */
    public function __construct(
        #[ApiProperty(required: true, schema: [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'userId' => ['type' => 'string', 'format' => 'uuid', 'description' => 'The principal id of the user.'],
                    'displayName' => ['type' => ['string', 'null'], 'description' => 'The name the provider last asserted.'],
                    'email' => ['type' => ['string', 'null'], 'description' => 'The email the provider last asserted.'],
                    'origin' => ['type' => 'string', 'enum' => ['manual', 'claim'], 'description' => 'manual for a member added by hand, claim for one that the group claim of their access token put into the group, who leaves it at the first login without the value.'],
                ],
                'required' => ['userId', 'displayName', 'email', 'origin'],
            ],
        ])]
        public array $items,
        #[ApiProperty(required: true)]
        public ?string $next,
        #[ApiProperty(required: true)]
        public ?string $previous,
    ) {}

    public static function fromView(GroupMembersView $view): self
    {
        return new self(
            array_map(static fn(GroupMemberView $member): array => ['userId' => $member->userId->toRfc4122(), 'displayName' => $member->displayName, 'email' => $member->email, 'origin' => $member->origin->value], $view->items),
            null === $view->nextAfter ? null : IdCursor::after(self::LIST, $view->nextAfter),
            null === $view->previousBefore ? null : IdCursor::before(self::LIST, $view->previousBefore),
        );
    }

    public function readIds(): array
    {
        return array_map(static fn(array $member): Uuid => Uuid::fromString($member['userId']), $this->items);
    }
}
