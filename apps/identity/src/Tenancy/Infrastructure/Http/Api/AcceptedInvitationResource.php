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
use GardenManager\Platform\Tenancy\Attribute\TenantLess;

/**
 * The tenant that the caller became a member of.
 */
#[TenantLess(reason: 'Whoever presents the token of an invitation is no member of its tenant yet.')]
#[ApiResource(
    shortName: 'AcceptedInvitation',
    operations: [
        new Post(
            uriTemplate: '/me/accept-invitation',
            status: 200,
            description: self::DESCRIPTION,
            openapi: new Operation(
                summary: 'Accept an invitation.',
                description: self::DESCRIPTION,
                responses: [
                    403 => new Response(PresentedInvitationResource::SUSPENDED),
                    404 => new Response(PresentedInvitationResource::UNKNOWN),
                    409 => new Response('The caller is a member of the tenant already and the invitation stays open (`already-member`), or the tenant is not active yet (`tenant-provisioning`).'),
                    410 => new Response(PresentedInvitationResource::GONE),
                ],
                requestBody: new RequestBody('The token of the link.', new ArrayObject(PresentedInvitationResource::BODY), true),
            ),
            input: InvitationTokenInput::class,
            processor: AcceptInvitationProcessor::class,
            name: 'accept_invitation',
        ),
    ],
)]
final readonly class AcceptedInvitationResource
{
    private const string DESCRIPTION = 'Makes the caller a member of the tenant of the invitation, whatever address their account has, and uses the invitation up.';

    public function __construct(
        #[ApiProperty(required: true)]
        public string $tenantId,
    ) {}
}
