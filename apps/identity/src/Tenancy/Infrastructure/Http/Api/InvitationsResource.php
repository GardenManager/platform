<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use GardenManager\Identity\Tenancy\Application\View\InvitationsView;
use GardenManager\Identity\Tenancy\Application\View\ListedInvitationView;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationState;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A page of the invitations of the tenant of the URL, with the opaque cursors of the next and the previous page, null
 * at the ends.
 */
#[ApiResource(
    shortName: 'Invitations',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/invitations',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            description: 'A page of the invitations of the tenant, the newest first, with the names and emails of those who created them.',
            provider: InvitationsProvider::class,
            parameters: [
                'cursor' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'The next or previous cursor of a page; the first page without it.',
                    required: false,
                ),
                'state' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => self::STATES],
                    description: 'Only the open invitations, which are pending or expired, or only the closed ones, which were accepted or revoked; all of them without it.',
                    required: false,
                    constraints: [new Assert\Choice(choices: self::STATES)],
                ),
            ],
            extraProperties: ['audit' => new RouteAudit(AuditClassification::SensitiveRead, 'identity.invitation', filters: ['state'])],
            name: 'invitations',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class InvitationsResource implements ReportsRead
{
    /** The name of the list in its cursors. */
    public const string LIST = 'invitations';

    private const array STATES = [InvitationState::Open->value, InvitationState::Closed->value];

    /**
     * @param list<array{id: string, tenantId: string, email: string|null, status: string, inviterId: string, inviterName: string|null, inviterEmail: string|null, createdAt: string, expiresAt: string}> $items
     */
    public function __construct(
        #[ApiProperty(required: true, schema: [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'tenantId' => ['type' => 'string'],
                    'email' => ['type' => ['string', 'null']],
                    'status' => InvitationResource::STATUS,
                    'inviterId' => ['type' => 'string'],
                    'inviterName' => ['type' => ['string', 'null'], 'description' => 'The name the provider last asserted for the user who created the invitation.'],
                    'inviterEmail' => ['type' => ['string', 'null'], 'description' => 'The email the provider last asserted for that user.'],
                    'createdAt' => ['type' => 'string', 'format' => 'date-time'],
                    'expiresAt' => ['type' => 'string', 'format' => 'date-time'],
                ],
                'required' => ['id', 'tenantId', 'email', 'status', 'inviterId', 'inviterName', 'inviterEmail', 'createdAt', 'expiresAt'],
            ],
        ])]
        public array $items,
        #[ApiProperty(required: true)]
        public ?string $next,
        #[ApiProperty(required: true)]
        public ?string $previous,
    ) {}

    public static function fromView(InvitationsView $view): self
    {
        return new self(
            array_map(self::item(...), $view->items),
            null === $view->nextAfter ? null : IdCursor::after(self::LIST, $view->nextAfter),
            null === $view->previousBefore ? null : IdCursor::before(self::LIST, $view->previousBefore),
        );
    }

    /**
     * @return array{id: string, tenantId: string, email: string|null, status: string, inviterId: string, inviterName: string|null, inviterEmail: string|null, createdAt: string, expiresAt: string}
     */
    private static function item(ListedInvitationView $listed): array
    {
        $invitation = InvitationResource::fromView($listed->invitation);

        return [
            'id' => $invitation->id,
            'tenantId' => $invitation->tenantId,
            'email' => $invitation->email,
            'status' => $invitation->status,
            'inviterId' => $invitation->inviterId,
            'inviterName' => $listed->inviter->displayName,
            'inviterEmail' => $listed->inviter->email,
            'createdAt' => $invitation->createdAt,
            'expiresAt' => $invitation->expiresAt,
        ];
    }

    public function readIds(): array
    {
        return array_map(static fn(array $invitation): Ulid => Ulid::fromString($invitation['id']), $this->items);
    }
}
