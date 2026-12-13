<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\HeaderParameter;
use ApiPlatform\Metadata\Post;
use DateTimeInterface;
use GardenManager\Identity\Tenancy\Application\Dto\CreateOrganizationInput;
use GardenManager\Identity\Tenancy\Application\View\OrganizationView;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;

/**
 * An organization, which owns tenants. Signing up answers the personal organization of the principal.
 */
#[TenantLess(reason: 'An organization is not tenant data: it owns tenants.')]
#[ApiResource(
    shortName: 'Organization',
    operations: [
        new Post(
            uriTemplate: '/organizations',
            defaults: [IdempotencyKeys::ROUTE_DEFAULT => true],
            parameters: [IdempotencyKeys::HEADER => new HeaderParameter(
                schema: ['type' => 'string', 'maxLength' => IdempotencyKeys::MAX_KEY_LENGTH],
                description: 'A key of the client for this request, such as a UUID: a repeated request with the same key gets the first answer again.',
                required: false,
            )],
            input: CreateOrganizationInput::class,
            processor: CreateOrganizationProcessor::class,
        ),
        new Post(
            uriTemplate: '/me/sign-up',
            status: 200,
            description: 'Creates the personal organization of the principal and its tenant, unless it has one, and answers the organization.',
            input: false,
            processor: SignUpProcessor::class,
            name: 'sign_up',
        ),
    ],
)]
final readonly class OrganizationResource
{
    public function __construct(
        public string $id,
        public string $name,
        public bool $personal,
        public string $createdAt,
    ) {}

    public static function fromView(OrganizationView $view): self
    {
        return new self((string) $view->id, $view->name, $view->personal, $view->createdAt->format(DateTimeInterface::RFC3339));
    }
}
