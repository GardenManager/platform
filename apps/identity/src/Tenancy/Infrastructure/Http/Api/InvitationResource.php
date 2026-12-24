<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\RequestBody;
use ArrayObject;
use GardenManager\Identity\Tenancy\Application\Dto\CreateInvitationInput;
use GardenManager\Identity\Tenancy\Application\View\InvitationView;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationAlreadyOpen;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationClosed;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationLimitReached;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\InviteeAlreadyMember;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Api\Concurrency\Versioned;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Ulid;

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
            extraProperties: ['problems' => [InvitationNotFound::class], 'audit' => new RouteAudit(AuditClassification::SensitiveRead, 'identity.invitation', id: 'id')],
            name: 'invitation',
        ),
        new Post(
            uriTemplate: '/tenants/{tenantId}/invitations',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            description: 'Invites someone to the tenant by email.',
            openapi: new Operation(
                summary: 'Invite someone to the tenant.',
                description: 'Sends the link of the invitation to the address, compared without case. The link works for 7 days and for whoever opens it, whatever address their account has.',
                requestBody: new RequestBody('Whom to invite.', new ArrayObject(['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 254]],
                    'required' => ['email'],
                ]]]), true),
            ),
            input: CreateInvitationInput::class,
            read: false,
            processor: CreateInvitationProcessor::class,
            extraProperties: ['problems' => [InvitationAlreadyOpen::class, InviteeAlreadyMember::class, InvitationLimitReached::class, ...GetCurrentUserQuery::PROBLEMS, 503], 'audit' => AuditClassification::Write],
            name: 'create_invitation',
        ),
        new Post(
            uriTemplate: '/tenants/{tenantId}/invitations/{id}/resend',
            status: 200,
            uriVariables: ['tenantId', 'id'],
            requirements: ['tenantId' => Requirement::ULID, 'id' => Requirement::ULID],
            description: 'Sends an open invitation again with a new link and a new expiry, also when it expired. The earlier link no longer works.',
            openapi: new Operation(
                summary: 'Send an invitation again.',
                description: 'Sends an open invitation again with a new link and a new expiry, also when it expired. The earlier link no longer works.',
            ),
            input: false,
            read: false,
            processor: ResendInvitationProcessor::class,
            extraProperties: ['problems' => [InvitationNotFound::class, InvitationClosed::class, InviteeAlreadyMember::class, InvitationLimitReached::class, ...GetCurrentUserQuery::PROBLEMS, 503], 'audit' => AuditClassification::Write],
            name: 'resend_invitation',
        ),
        new Post(
            uriTemplate: '/tenants/{tenantId}/invitations/{id}/revoke',
            status: 200,
            uriVariables: ['tenantId', 'id'],
            requirements: ['tenantId' => Requirement::ULID, 'id' => Requirement::ULID],
            description: 'Revokes an open invitation, whose link no longer works, and erases its address.',
            openapi: new Operation(
                summary: 'Revoke an invitation.',
                description: 'Revokes an open invitation, whose link no longer works, and erases its address.',
            ),
            input: false,
            read: false,
            processor: RevokeInvitationProcessor::class,
            extraProperties: ['problems' => [InvitationNotFound::class, InvitationClosed::class], 'audit' => AuditClassification::Write],
            name: 'revoke_invitation',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class InvitationResource implements ReportsRead, Versioned
{
    public const array STATUS = ['type' => 'string', 'enum' => ['pending', InvitationView::EXPIRED, 'accepted', 'revoked']];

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
        #[ApiProperty(readable: false, writable: false)]
        private int $version,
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
            $view->version,
        );
    }

    public function version(): int
    {
        return $this->version;
    }

    public function readIds(): array
    {
        return [Ulid::fromString($this->id)];
    }
}
