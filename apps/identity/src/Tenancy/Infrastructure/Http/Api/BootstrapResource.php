<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use ArrayObject;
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
            openapi: new Operation(
                summary: 'Redeem a one-time token to become the first cell operator.',
                description: 'Requires a login record. Each principal has five attempts per minute. Repeating a successful request fails even with the same idempotency key.',
                responses: [
                    204 => new Response('The caller became the first operator.'),
                    400 => new Response('The token is invalid, expired or already used.'),
                    401 => new Response('Authentication is required.'),
                    404 => new Response('The login hook has not created a user record.'),
                    429 => new Response('Too many redemption attempts.', headers: new ArrayObject([
                        'Retry-After' => ['description' => 'Seconds until the next attempt.', 'schema' => ['type' => 'integer', 'minimum' => 1]],
                    ])),
                    503 => new Response('The rate limiter is unavailable. No operator was granted.'),
                ],
            ),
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
