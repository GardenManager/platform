<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupFull;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupMemberNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Platform\Api\Audit\AuditClassification;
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
                description: 'The user, by the principal id, gains what the group gives its members; a user who is in the group already stays in it as one added by hand.',
                responses: [
                    204 => new Response('The user is in the group.'),
                ],
            ),
            input: false,
            output: false,
            read: false,
            deserialize: false,
            processor: AddGroupMemberProcessor::class,
            extraProperties: ['problems' => [GroupNotFound::class, MembershipNotFound::class, GroupFull::class], 'audit' => AuditClassification::Write],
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
                ],
            ),
            output: false,
            read: false,
            processor: RemoveGroupMemberProcessor::class,
            extraProperties: ['problems' => [GroupNotFound::class, GroupMemberNotFound::class], 'audit' => AuditClassification::Write],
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
