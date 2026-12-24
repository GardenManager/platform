<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\RequestBody;
use ArrayObject;
use GardenManager\Identity\Tenancy\Application\Dto\InvitationTokenInput;
use GardenManager\Identity\Tenancy\Domain\Exception\AlreadyMember;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationAlreadyAccepted;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationExpired;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationRevoked;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Platform\Tenancy\Http\TenantStatusGate;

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
                requestBody: new RequestBody('The token of the link.', new ArrayObject(PresentedInvitationResource::BODY), true),
            ),
            input: InvitationTokenInput::class,
            processor: AcceptInvitationProcessor::class,
            extraProperties: ['problems' => [
                ...TenantStatusGate::PROBLEMS,
                ...GetCurrentUserQuery::PROBLEMS,
                InvitationNotFound::class,
                InvitationExpired::class,
                InvitationRevoked::class,
                InvitationAlreadyAccepted::class,
                AlreadyMember::class,
            ], 'audit' => AuditClassification::Write],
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
