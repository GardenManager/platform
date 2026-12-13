<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\HeaderParameter;
use ApiPlatform\Metadata\Post;
use GardenManager\Identity\Tenancy\Application\Dto\CreateTenantInput;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * A tenant of an organization, as it was created: row-level security shows a tenant only inside its own tenant, so the
 * request that creates it, which runs outside any tenant, cannot read it back.
 */
#[TenantLess(reason: 'A tenant is created outside any tenant, since it does not exist yet.')]
#[ApiResource(
    shortName: 'Tenant',
    operations: [
        new Post(
            uriTemplate: '/organizations/{organizationId}/tenants',
            uriVariables: ['organizationId'],
            requirements: ['organizationId' => Requirement::ULID],
            defaults: [IdempotencyKeys::ROUTE_DEFAULT => true],
            parameters: [IdempotencyKeys::HEADER => new HeaderParameter(
                schema: ['type' => 'string', 'maxLength' => IdempotencyKeys::MAX_KEY_LENGTH],
                description: 'A key of the client for this request, such as a UUID: a repeated request with the same key gets the first answer again.',
                required: false,
            )],
            input: CreateTenantInput::class,
            processor: CreateTenantProcessor::class,
        ),
    ],
)]
final readonly class TenantResource
{
    public function __construct(
        public string $id,
        public string $organizationId,
        public string $name,
    ) {}
}
