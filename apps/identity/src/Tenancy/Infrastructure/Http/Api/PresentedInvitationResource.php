<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\Model\Response;
use ArrayObject;
use GardenManager\Identity\Tenancy\Application\Dto\InvitationTokenInput;
use GardenManager\Identity\Tenancy\Application\View\PresentedInvitationView;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;

/**
 * An invitation as whoever presents its token sees it before they accept it.
 */
#[TenantLess(reason: 'Whoever presents the token of an invitation is no member of its tenant yet.')]
#[ApiResource(
    shortName: 'PresentedInvitation',
    operations: [
        new Post(
            uriTemplate: '/me/preview-invitation',
            status: 200,
            description: self::DESCRIPTION,
            openapi: new Operation(
                summary: 'Show what an invitation invites to.',
                description: self::DESCRIPTION,
                responses: [
                    403 => new Response(self::SUSPENDED),
                    404 => new Response(self::UNKNOWN),
                    409 => new Response('The tenant is not active yet (`tenant-provisioning`).'),
                    410 => new Response(self::GONE),
                ],
                requestBody: new RequestBody('The token of the link.', new ArrayObject(self::BODY), true),
            ),
            input: InvitationTokenInput::class,
            processor: PreviewInvitationProcessor::class,
            name: 'preview_invitation',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class PresentedInvitationResource
{
    public const array BODY = ['application/json' => ['schema' => [
        'type' => 'object',
        'properties' => ['token' => ['type' => 'string', 'writeOnly' => true]],
        'required' => ['token'],
    ]]];
    public const string UNKNOWN = 'No invitation has the token, also when a newer link replaced it (`invitation-not-found`), or the login hook has not created a user record (`user-not-found`).';
    public const string GONE = 'The invitation expired (`invitation-expired`), was revoked (`invitation-revoked`) or was accepted already (`invitation-already-accepted`), or its tenant is being deleted (`tenant-deleting`).';
    public const string SUSPENDED = 'The tenant is suspended (`tenant-suspended`), or the caller is no user (`not-a-user`).';

    private const string DESCRIPTION = 'What the token of an invitation invites the caller to. It is a POST so that no URL holds the token, and changes nothing.';

    public function __construct(
        #[ApiProperty(required: true)]
        public string $tenantId,
        #[ApiProperty(required: true)]
        public string $tenantName,
        #[ApiProperty(required: true, description: 'The display name of the user who created the invitation, null when they have none.')]
        public ?string $inviterName,
        #[ApiProperty(required: true, schema: ['type' => 'string', 'format' => 'date-time'])]
        public string $expiresAt,
        #[ApiProperty(required: true, description: 'Whether the caller is a member of the tenant already, who cannot accept the invitation.')]
        public bool $member,
    ) {}

    public static function fromView(PresentedInvitationView $view): self
    {
        return new self((string) $view->tenantId, $view->tenantName, $view->inviterName, $view->expiresAt->format(DATE_RFC3339), $view->member);
    }
}
