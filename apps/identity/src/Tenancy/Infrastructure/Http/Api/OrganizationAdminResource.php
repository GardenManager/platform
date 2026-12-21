<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * A user who administers an organization and every tenant of it. The answers have no body.
 */
#[TenantLess(reason: 'An organization and its admins belong to no tenant.')]
#[ApiResource(
    shortName: 'OrganizationAdmin',
    operations: [
        new Put(
            uriTemplate: '/organizations/{organizationId}/admins/{userId}',
            uriVariables: ['organizationId', 'userId'],
            requirements: ['organizationId' => Requirement::ULID, 'userId' => Requirement::UUID],
            status: 204,
            description: 'Makes the user an admin of the organization and of every tenant of it.',
            openapi: new Operation(
                summary: 'Make a user an admin of the organization.',
                description: 'The user, by the principal id, becomes an admin of the organization and of every tenant of it; a user who is one already changes nothing. The user has to have signed in once.',
                responses: [
                    204 => new Response('The user is an admin of the organization.'),
                    401 => new Response('Authentication is required.'),
                    403 => new Response('The caller may not manage the admins of the organization, or it does not exist.'),
                    404 => new Response('The user has no user record.'),
                ],
            ),
            input: false,
            output: false,
            read: false,
            deserialize: false,
            processor: GrantOrganizationAdminProcessor::class,
            name: 'grant_organization_admin',
        ),
        new Delete(
            uriTemplate: '/organizations/{organizationId}/admins/{userId}',
            uriVariables: ['organizationId', 'userId'],
            requirements: ['organizationId' => Requirement::ULID, 'userId' => Requirement::UUID],
            description: 'Takes the admin of the organization away from the user.',
            openapi: new Operation(
                summary: 'Revoke the admin of the organization from a user.',
                description: 'The user, by the principal id, is no longer an admin of the organization and keeps only the tenants of it they hold a membership of. The last admin of an organization stays.',
                responses: [
                    204 => new Response('The user is no admin of the organization.'),
                    401 => new Response('Authentication is required.'),
                    403 => new Response('The caller may not manage the admins of the organization, or it does not exist.'),
                    404 => new Response('The user is no admin of the organization.'),
                    409 => new Response('The user is the last admin of the organization.'),
                ],
            ),
            output: false,
            read: false,
            processor: RevokeOrganizationAdminProcessor::class,
            name: 'revoke_organization_admin',
        ),
    ],
)]
final readonly class OrganizationAdminResource
{
    public function __construct(
        public string $organizationId,
        public string $userId,
    ) {}
}
