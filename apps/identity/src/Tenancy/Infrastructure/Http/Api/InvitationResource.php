<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\HeaderParameter;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\Model\Response;
use ArrayObject;
use GardenManager\Identity\Tenancy\Application\Dto\CreateInvitationInput;
use GardenManager\Identity\Tenancy\Application\View\InvitationView;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * An invitation to the tenant of the URL. Its token is in no answer: only the email holds the link.
 */
#[ApiResource(
    shortName: 'Invitation',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/invitations/{id}',
            uriVariables: ['tenantId', 'id'],
            requirements: ['tenantId' => Requirement::ULID, 'id' => Requirement::ULID],
            description: 'An invitation of the tenant.',
            provider: InvitationProvider::class,
            name: 'invitation',
        ),
        new Post(
            uriTemplate: '/tenants/{tenantId}/invitations',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            defaults: [IdempotencyKeys::ROUTE_DEFAULT => true],
            parameters: [IdempotencyKeys::HEADER => new HeaderParameter(schema: self::KEY, description: self::KEY_DESCRIPTION, required: false)],
            description: 'Invites someone to the tenant by email.',
            openapi: new Operation(
                summary: 'Invite someone to the tenant.',
                description: 'Sends the link of the invitation to the address, compared without case. The link works for 7 days and for whoever opens it, whatever address their account has.',
                responses: [
                    409 => new Response('The tenant has an open invitation for that address, also when it expired.'),
                    429 => new Response(self::TOO_MANY),
                    503 => new Response(self::NOT_COUNTED),
                ],
                requestBody: new RequestBody('Whom to invite.', new ArrayObject(['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 254]],
                    'required' => ['email'],
                ]]]), true),
            ),
            input: CreateInvitationInput::class,
            read: false,
            processor: CreateInvitationProcessor::class,
            name: 'create_invitation',
        ),
        new Post(
            uriTemplate: '/tenants/{tenantId}/invitations/{id}/resend',
            status: 200,
            uriVariables: ['tenantId', 'id'],
            requirements: ['tenantId' => Requirement::ULID, 'id' => Requirement::ULID],
            defaults: [IdempotencyKeys::ROUTE_DEFAULT => true],
            parameters: [IdempotencyKeys::HEADER => new HeaderParameter(schema: self::KEY, description: self::KEY_DESCRIPTION, required: false)],
            description: 'Sends an open invitation again with a new link and a new expiry, also when it expired. The earlier link no longer works.',
            openapi: new Operation(
                summary: 'Send an invitation again.',
                description: 'Sends an open invitation again with a new link and a new expiry, also when it expired. The earlier link no longer works.',
                responses: [
                    409 => new Response('The invitation was accepted or revoked.'),
                    429 => new Response(self::TOO_MANY),
                    503 => new Response(self::NOT_COUNTED),
                ],
            ),
            input: false,
            read: false,
            processor: ResendInvitationProcessor::class,
            name: 'resend_invitation',
        ),
        new Post(
            uriTemplate: '/tenants/{tenantId}/invitations/{id}/revoke',
            status: 200,
            uriVariables: ['tenantId', 'id'],
            requirements: ['tenantId' => Requirement::ULID, 'id' => Requirement::ULID],
            defaults: [IdempotencyKeys::ROUTE_DEFAULT => true],
            parameters: [IdempotencyKeys::HEADER => new HeaderParameter(schema: self::KEY, description: self::KEY_DESCRIPTION, required: false)],
            description: 'Revokes an open invitation, whose link no longer works, and erases its address.',
            openapi: new Operation(
                summary: 'Revoke an invitation.',
                description: 'Revokes an open invitation, whose link no longer works, and erases its address.',
                responses: [
                    409 => new Response('The invitation was accepted or revoked already.'),
                ],
            ),
            input: false,
            read: false,
            processor: RevokeInvitationProcessor::class,
            name: 'revoke_invitation',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class InvitationResource
{
    public const array STATUS = ['type' => 'string', 'enum' => ['pending', InvitationView::EXPIRED, 'accepted', 'revoked']];

    private const array KEY = ['type' => 'string', 'maxLength' => IdempotencyKeys::MAX_KEY_LENGTH];
    private const string KEY_DESCRIPTION = 'A key of the client for this request, such as a UUID: a repeated request with the same key gets the first answer again.';
    private const string TOO_MANY = 'The user or the tenant sent too many invitations; Retry-After gives the seconds until the next one.';
    private const string NOT_COUNTED = 'The emails cannot be counted, so none is sent.';

    public function __construct(
        #[ApiProperty(required: true)]
        public string $id,
        #[ApiProperty(required: true)]
        public string $tenantId,
        #[ApiProperty(required: true, description: 'The invited address in lowercase, null once the invitation was accepted or revoked.')]
        public ?string $email,
        #[ApiProperty(required: true, schema: self::STATUS)]
        public string $status,
        #[ApiProperty(required: true, description: 'The principal id of the user who created the invitation.')]
        public string $inviterId,
        #[ApiProperty(required: true, schema: ['type' => 'string', 'format' => 'date-time'])]
        public string $createdAt,
        #[ApiProperty(required: true, schema: ['type' => 'string', 'format' => 'date-time'])]
        public string $expiresAt,
    ) {}

    public static function fromView(InvitationView $view): self
    {
        return new self(
            (string) $view->id,
            (string) $view->tenantId,
            $view->email,
            $view->status,
            $view->inviterId->toRfc4122(),
            $view->createdAt->format(DATE_RFC3339),
            $view->expiresAt->format(DATE_RFC3339),
        );
    }
}
