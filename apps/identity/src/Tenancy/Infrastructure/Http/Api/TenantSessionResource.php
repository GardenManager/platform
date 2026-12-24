<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use GardenManager\Platform\Api\Audit\AuditClassification;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The work of the principal in the tenant of the URL. The answer has no body.
 */
#[ApiResource(
    shortName: 'TenantSession',
    operations: [
        new Post(
            uriTemplate: '/tenants/{tenantId}/me/session',
            uriVariables: ['tenantId'],
            status: 204,
            requirements: ['tenantId' => Requirement::ULID],
            description: 'Records that the caller entered the tenant.',
            openapi: new Operation(
                summary: 'Enter a tenant.',
                description: 'Records in the audit log of the tenant that the caller switched to it. For a client that knows the tenant the caller used last, and calls it only when that was another one or none.',
                responses: [
                    204 => new Response('The switch is recorded.'),
                ],
            ),
            input: false,
            output: false,
            processor: EnterTenantProcessor::class,
            extraProperties: ['audit' => AuditClassification::Write],
            name: 'enter_tenant',
        ),
    ],
)]
final readonly class TenantSessionResource
{
    public function __construct(
        public string $tenantId,
    ) {}
}
