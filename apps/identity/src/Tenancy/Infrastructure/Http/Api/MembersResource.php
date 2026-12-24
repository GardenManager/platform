<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use GardenManager\Identity\Tenancy\Application\View\TenantMembersView;
use GardenManager\Identity\Tenancy\Application\View\TenantMemberView;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A page of the members of the tenant of the URL, with the opaque cursors of the next and the previous page, null at the
 * ends.
 */
#[ApiResource(
    shortName: 'Members',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/members',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            description: 'A page of the members of the tenant in the order they joined it, with their names and emails, for who manages members, groups or roles.',
            provider: MembersProvider::class,
            parameters: [
                'cursor' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'The next or previous cursor of a page; the first page without it.',
                    required: false,
                ),
                'notInGroup' => new QueryParameter(
                    schema: ['type' => 'string', 'pattern' => '^[0-7][0-9A-HJKMNP-TV-Z]{25}$'],
                    description: 'The id of a group of the tenant: only the members who are not in it, for who manages groups; not together with withoutRole or search.',
                    required: false,
                    constraints: [new Assert\NotBlank(allowNull: true), new Assert\Regex('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D')],
                ),
                'withoutRole' => new QueryParameter(
                    schema: ['type' => 'string', 'pattern' => '^[0-7][0-9A-HJKMNP-TV-Z]{25}$'],
                    description: 'The id of a role of the tenant: only the members that it is not assigned to themselves, for who manages roles; not together with notInGroup or search.',
                    required: false,
                    constraints: [new Assert\NotBlank(allowNull: true), new Assert\Regex('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D')],
                ),
                'search' => new QueryParameter(
                    schema: ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_SEARCH_LENGTH],
                    description: 'A part of a name or an email, in any case: only the members who have it in theirs; not together with notInGroup or withoutRole.',
                    required: false,
                    constraints: [new Assert\NotBlank(allowNull: true, normalizer: 'trim'), new Assert\Length(max: self::MAX_SEARCH_LENGTH), new Assert\Regex('/^\P{Cc}*$/Du', message: 'The search has a control character.')],
                ),
            ],
            extraProperties: ['problems' => [GroupNotFound::class, RoleNotFound::class, 400], 'audit' => new RouteAudit(AuditClassification::SensitiveRead, 'identity.user', filters: ['notInGroup', 'withoutRole'])],
            name: 'members',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class MembersResource implements ReportsRead
{
    /** The name of the list in its cursors. */
    public const string LIST = 'members';

    /** The longest email of a user record. */
    public const int MAX_SEARCH_LENGTH = 320;

    /**
     * @param list<array{userId: string, displayName: string|null, email: string|null, role: string}> $items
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
                    'role' => ['type' => 'string', 'enum' => [MembershipRole::Owner->value, MembershipRole::Member->value]],
                ],
                'required' => ['userId', 'displayName', 'email', 'role'],
            ],
        ])]
        public array $items,
        #[ApiProperty(required: true)]
        public ?string $next,
        #[ApiProperty(required: true)]
        public ?string $previous,
    ) {}

    public static function fromView(TenantMembersView $view): self
    {
        return new self(
            array_map(static fn(TenantMemberView $member): array => ['userId' => $member->userId->toRfc4122(), 'displayName' => $member->displayName, 'email' => $member->email, 'role' => $member->role], $view->items),
            null === $view->nextAfter ? null : IdCursor::after(self::LIST, $view->nextAfter),
            null === $view->previousBefore ? null : IdCursor::before(self::LIST, $view->previousBefore),
        );
    }

    public function readIds(): array
    {
        return array_map(static fn(array $member): Uuid => Uuid::fromString($member['userId']), $this->items);
    }
}
