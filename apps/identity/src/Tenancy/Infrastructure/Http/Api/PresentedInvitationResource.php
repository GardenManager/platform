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
use GardenManager\Identity\Tenancy\Application\View\PresentedInvitationView;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationAlreadyAccepted;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationExpired;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationRevoked;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Platform\Tenancy\Http\TenantStatusGate;
use Symfony\Component\Uid\Ulid;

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
                requestBody: new RequestBody('The token of the link.', new ArrayObject(self::BODY), true),
            ),
            input: InvitationTokenInput::class,
            processor: PreviewInvitationProcessor::class,
            extraProperties: ['problems' => [
                ...TenantStatusGate::PROBLEMS,
                ...GetCurrentUserQuery::PROBLEMS,
                InvitationNotFound::class,
                InvitationExpired::class,
                InvitationRevoked::class,
                InvitationAlreadyAccepted::class,
            ], 'audit' => new RouteAudit(AuditClassification::SensitiveRead, 'identity.invitation')],
            name: 'preview_invitation',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class PresentedInvitationResource implements ReportsRead
{
    public const array BODY = ['application/json' => ['schema' => [
        'type' => 'object',
        'properties' => ['token' => ['type' => 'string', 'writeOnly' => true]],
        'required' => ['token'],
    ]]];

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
        #[ApiProperty(readable: false, writable: false)]
        private Ulid $invitationId,
    ) {}

    public static function fromView(PresentedInvitationView $view): self
    {
        return new self((string) $view->tenantId, $view->tenantName, $view->inviterName, $view->expiresAt->format(DATE_RFC3339), $view->member, $view->invitationId);
    }

    public function readIds(): array
    {
        return [$this->invitationId];
    }
}
