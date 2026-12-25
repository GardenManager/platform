<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\Response;
use GardenManager\Identity\Tenancy\Application\Dto\DeleteTenantInput;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNameNotConfirmed;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The deletion of a tenant, by an admin of its organization or by the operator of the cell. The answers have no body.
 */
#[TenantLess(reason: 'The gate of a suspended tenant, which can be deleted too, refuses everyone, and the operator of the cell is no member.')]
#[ApiResource(
    shortName: 'TenantDeletion',
    operations: [
        new Put(
            uriTemplate: '/organizations/{organizationId}/tenants/{id}/deletion',
            uriVariables: ['organizationId', 'id'],
            requirements: ['organizationId' => Requirement::ULID, 'id' => Requirement::ULID],
            status: 202,
            description: 'Deletes the tenant for an admin of its organization.',
            openapi: new Operation(
                summary: 'Delete a tenant of the organization.',
                description: self::DESCRIPTION . ' A tenant of another organization answers as one that does not exist.',
                parameters: [
                    new Parameter('organizationId', 'path', 'The id of the organization.', true, schema: ['type' => 'string']),
                    new Parameter('id', 'path', 'The id of the tenant.', true, schema: ['type' => 'string']),
                ],
                responses: [
                    202 => new Response('The tenant is being deleted.'),
                ],
            ),
            input: DeleteTenantInput::class,
            output: false,
            read: false,
            processor: DeleteTenantProcessor::class,
            extraProperties: ['problems' => [NotAUser::class, TenantNotFound::class, TenantNameNotConfirmed::class], 'audit' => AuditClassification::Write],
            name: 'delete_tenant',
        ),
        new Put(
            uriTemplate: '/cell/tenants/{id}/deletion',
            uriVariables: ['id'],
            requirements: ['id' => Requirement::ULID],
            status: 202,
            description: 'Deletes the tenant for the operator of the cell.',
            openapi: new Operation(
                summary: 'Delete a tenant of the cell.',
                description: self::DESCRIPTION,
                parameters: [new Parameter('id', 'path', 'The id of the tenant.', true, schema: ['type' => 'string'])],
                responses: [
                    202 => new Response('The tenant is being deleted.'),
                ],
            ),
            input: DeleteTenantInput::class,
            output: false,
            read: false,
            processor: DeleteAnyTenantProcessor::class,
            extraProperties: ['problems' => [NotAUser::class, TenantNotFound::class, TenantNameNotConfirmed::class], 'audit' => AuditClassification::Write],
            name: 'delete_cell_tenant',
        ),
    ],
)]
final readonly class TenantDeletionResource
{
    private const string DESCRIPTION = 'The name of the tenant confirms the deletion, which cannot be undone. Every request of the tenant is refused from the answer on, and a workflow removes its access, its memberships, invitations, groups and roles, and then the tenant itself, with a personal organization that is left without a tenant. Its audit log stays until its retention ends. A tenant in any status can be deleted; for one that is being deleted, another workflow takes the place of one that was lost.';

    public function __construct(
        public string $organizationId,
        public string $id,
    ) {}
}
