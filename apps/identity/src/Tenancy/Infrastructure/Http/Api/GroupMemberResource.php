<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * A member of a group of the tenant of the URL. The answers have no body.
 */
#[ApiResource(
    shortName: 'GroupMember',
    operations: [
        new Put(
            uriTemplate: '/tenants/{tenantId}/groups/{groupId}/members/{userId}',
            uriVariables: ['tenantId', 'groupId', 'userId'],
            requirements: ['tenantId' => Requirement::ULID, 'groupId' => Requirement::ULID, 'userId' => Requirement::UUID],
            status: 204,
            description: 'Puts a member of the tenant into the group.',
            openapi: new Operation(
                summary: 'Put a member of the tenant into the group.',
                description: 'The user, by the principal id, gains what the group gives its members; a user who is in the group already changes nothing.',
                responses: [
                    204 => new Response('The user is in the group.'),
                    401 => new Response('Authentication is required.'),
                    403 => new Response('The caller may not manage the groups of the tenant.'),
                    404 => new Response('The tenant has no such group, or the user is no member of the tenant.'),
                    409 => new Response('The group has as many members as a group takes in.'),
                ],
            ),
            input: false,
            output: false,
            read: false,
            deserialize: false,
            processor: AddGroupMemberProcessor::class,
            name: 'add_group_member',
        ),
        new Delete(
            uriTemplate: '/tenants/{tenantId}/groups/{groupId}/members/{userId}',
            uriVariables: ['tenantId', 'groupId', 'userId'],
            requirements: ['tenantId' => Requirement::ULID, 'groupId' => Requirement::ULID, 'userId' => Requirement::UUID],
            description: 'Takes a user out of the group.',
            openapi: new Operation(
                summary: 'Take a user out of the group.',
                description: 'The user, by the principal id, loses what the group gave them at their next request and stays a member of the tenant.',
                responses: [
                    204 => new Response('The user is not in the group.'),
                    401 => new Response('Authentication is required.'),
                    403 => new Response('The caller may not manage the groups of the tenant.'),
                    404 => new Response('The tenant has no such group, or the user is not in it.'),
                ],
            ),
            output: false,
            read: false,
            processor: RemoveGroupMemberProcessor::class,
            name: 'remove_group_member',
        ),
    ],
)]
final readonly class GroupMemberResource
{
    public function __construct(
        public string $tenantId,
        public string $groupId,
        public string $userId,
    ) {}
}
