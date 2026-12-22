<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use GardenManager\Identity\Tenancy\Application\View\InvitationsView;
use Symfony\Component\Routing\Requirement\Requirement;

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
            description: 'A page of the invitations of the tenant in the order of their ids, the oldest first, those accepted or revoked included.',
            provider: InvitationsProvider::class,
            parameters: ['cursor' => new QueryParameter(
                schema: ['type' => 'string'],
                description: 'The next or previous cursor of a page; the first page without it.',
                required: false,
            )],
            name: 'invitations',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class InvitationsResource
{
    /** The name of the list in its cursors. */
    public const string LIST = 'invitations';

    /**
     * @param list<InvitationResource> $items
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
                    'createdAt' => ['type' => 'string', 'format' => 'date-time'],
                    'expiresAt' => ['type' => 'string', 'format' => 'date-time'],
                ],
                'required' => ['id', 'tenantId', 'email', 'status', 'inviterId', 'createdAt', 'expiresAt'],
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
            array_map(InvitationResource::fromView(...), $view->items),
            null === $view->nextAfter ? null : IdCursor::after(self::LIST, $view->nextAfter),
            null === $view->previousBefore ? null : IdCursor::before(self::LIST, $view->previousBefore),
        );
    }
}
