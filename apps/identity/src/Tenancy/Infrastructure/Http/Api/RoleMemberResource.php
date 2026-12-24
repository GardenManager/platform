<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleAssignmentNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleFull;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Platform\Api\Audit\AuditClassification;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * A member of the tenant of the URL that a role is assigned to. The answers have no body.
 */
#[ApiResource(
    shortName: 'RoleMember',
    operations: [
        new Put(
            uriTemplate: '/tenants/{tenantId}/roles/{roleId}/members/{userId}',
            uriVariables: ['tenantId', 'roleId', 'userId'],
            requirements: ['tenantId' => Requirement::ULID, 'roleId' => Requirement::ULID, 'userId' => Requirement::UUID],
            status: 204,
            description: 'Assigns a role to a member of the tenant.',
            openapi: new Operation(
                summary: 'Assign a role to a member of the tenant.',
                description: 'The member, by the principal id, holds the permissions of the role from now on; a role that the member has already changes nothing.',
                responses: [
                    204 => new Response('The role is assigned.'),
                ],
            ),
            input: false,
            output: false,
            read: false,
            deserialize: false,
            processor: AssignRoleToMemberProcessor::class,
            extraProperties: ['problems' => [RoleNotFound::class, MembershipNotFound::class, RoleFull::class], 'audit' => AuditClassification::Write],
            name: 'assign_role_to_member',
        ),
        new Delete(
            uriTemplate: '/tenants/{tenantId}/roles/{roleId}/members/{userId}',
            uriVariables: ['tenantId', 'roleId', 'userId'],
            requirements: ['tenantId' => Requirement::ULID, 'roleId' => Requirement::ULID, 'userId' => Requirement::UUID],
            description: 'Takes a role back from a member of the tenant.',
            openapi: new Operation(
                summary: 'Take a role back from a member of the tenant.',
                description: 'The member, by the principal id, loses what the role gave them at their next request, and keeps what they hold through a group or another role.',
                responses: [
                    204 => new Response('The role is not assigned any more.'),
                ],
            ),
            output: false,
            read: false,
            processor: UnassignRoleFromMemberProcessor::class,
            extraProperties: ['problems' => [RoleNotFound::class, RoleAssignmentNotFound::class], 'audit' => AuditClassification::Write],
            name: 'unassign_role_from_member',
        ),
    ],
)]
final readonly class RoleMemberResource
{
    public function __construct(
        public string $tenantId,
        public string $roleId,
        public string $userId,
    ) {}
}
