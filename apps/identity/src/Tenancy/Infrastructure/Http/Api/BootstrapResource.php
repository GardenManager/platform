<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use SensitiveParameter;

#[TenantLess(reason: 'The first operator belongs to the cell, before any tenant exists.')]
#[ApiResource(
    shortName: 'Bootstrap',
    operations: [
        new Post(
            uriTemplate: '/me/redeem-bootstrap-token',
            status: 204,
            description: 'Grants the authenticated user the first operator role once. Repeating the request fails even with the same idempotency key.',
            output: false,
            processor: RedeemBootstrapTokenProcessor::class,
            name: 'redeem_bootstrap_token',
        ),
    ],
)]
final readonly class BootstrapResource
{
    public function __construct(
        #[ApiProperty(required: true, writable: true, schema: ['type' => 'string', 'writeOnly' => true])]
        #[SensitiveParameter]
        public string $token,
    ) {}
}
