<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use GardenManager\Identity\Tenancy\Application\View\TenantMemberView;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

/**
 * The owners of the tenant of the URL, so few that they need no pages.
 */
#[ApiResource(
    shortName: 'Owners',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/owners',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            description: 'Every owner of the tenant with their name and email, in the order they joined it, for an owner and an admin of the organization.',
            provider: OwnersProvider::class,
            extraProperties: ['audit' => new RouteAudit(AuditClassification::SensitiveRead, 'identity.user')],
            name: 'owners',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class OwnersResource implements ReportsRead
{
    /**
     * @param list<array{userId: string, displayName: string|null, email: string|null}> $owners
     */
    public function __construct(
        #[ApiProperty(required: true, schema: [
            'type' => 'array',
            'maxItems' => Membership::MAX_OWNERS,
            'items' => [
                'type' => 'object',
                'properties' => [
                    'userId' => ['type' => 'string', 'format' => 'uuid', 'description' => 'The principal id of the user.'],
                    'displayName' => ['type' => ['string', 'null'], 'description' => 'The name the provider last asserted.'],
                    'email' => ['type' => ['string', 'null'], 'description' => 'The email the provider last asserted.'],
                ],
                'required' => ['userId', 'displayName', 'email'],
            ],
        ])]
        public array $owners,
    ) {}

    /**
     * @param list<TenantMemberView> $owners
     */
    public static function fromViews(array $owners): self
    {
        return new self(array_map(static fn(TenantMemberView $owner): array => [
            'userId' => $owner->userId->toRfc4122(),
            'displayName' => $owner->displayName,
            'email' => $owner->email,
        ], $owners));
    }

    public function readIds(): array
    {
        return array_map(static fn(array $owner): Uuid => Uuid::fromString($owner['userId']), $this->owners);
    }
}
