<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleAssignmentNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleFull;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Platform\Api\Audit\AuditClassification;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * A group of the tenant of the URL that a role is assigned to. The answers have no body.
 */
#[ApiResource(
    shortName: 'RoleGroup',
    operations: [
        new Put(
            uriTemplate: '/tenants/{tenantId}/roles/{roleId}/groups/{groupId}',
            uriVariables: ['tenantId', 'roleId', 'groupId'],
            requirements: ['tenantId' => Requirement::ULID, 'roleId' => Requirement::ULID, 'groupId' => Requirement::ULID],
            status: 204,
            description: 'Assigns a role to a group of the tenant.',
            openapi: new Operation(
                summary: 'Assign a role to a group of the tenant.',
                description: 'Every member of the group holds the permissions of the role from now on; a role that the group has already changes nothing.',
                responses: [
                    204 => new Response('The role is assigned.'),
                ],
            ),
            input: false,
            output: false,
            read: false,
            deserialize: false,
            processor: AssignRoleToGroupProcessor::class,
            extraProperties: ['problems' => [RoleNotFound::class, GroupNotFound::class, RoleFull::class], 'audit' => AuditClassification::Write],
            name: 'assign_role_to_group',
        ),
        new Delete(
            uriTemplate: '/tenants/{tenantId}/roles/{roleId}/groups/{groupId}',
            uriVariables: ['tenantId', 'roleId', 'groupId'],
            requirements: ['tenantId' => Requirement::ULID, 'roleId' => Requirement::ULID, 'groupId' => Requirement::ULID],
            description: 'Takes a role back from a group of the tenant.',
            openapi: new Operation(
                summary: 'Take a role back from a group of the tenant.',
                description: 'The members of the group lose what the role gave them within 10 seconds, and keep what they hold otherwise.',
                responses: [
                    204 => new Response('The role is not assigned any more.'),
                ],
            ),
            output: false,
            read: false,
            processor: UnassignRoleFromGroupProcessor::class,
            extraProperties: ['problems' => [RoleNotFound::class, RoleAssignmentNotFound::class], 'audit' => AuditClassification::Write],
            name: 'unassign_role_from_group',
        ),
    ],
)]
final readonly class RoleGroupResource
{
    public function __construct(
        public string $tenantId,
        public string $roleId,
        public string $groupId,
    ) {}
}
