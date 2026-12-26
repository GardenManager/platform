<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\Response;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantStatusTransitionNotAllowed;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The suspension of a tenant by the operator of the cell. The answers have no body.
 */
#[TenantLess(reason: 'The operator of the cell is no member of the tenant, and the gate of a suspended tenant refuses everyone.')]
#[ApiResource(
    shortName: 'TenantSuspension',
    operations: [
        new Put(
            uriTemplate: '/cell/tenants/{id}/suspension',
            uriVariables: ['id'],
            requirements: ['id' => Requirement::ULID],
            status: 204,
            description: 'Suspends the tenant.',
            openapi: new Operation(
                summary: 'Suspend a tenant.',
                description: 'Every request of the tenant is refused from the answer on, and a workflow deletes the access of its users. Their memberships, groups and roles stay for the resumption. Only an active tenant can be suspended. A suspended one stays as it is; when the workflow of its suspension was lost, another one takes its place.',
                parameters: [new Parameter('id', 'path', 'The id of the tenant.', true, schema: ['type' => 'string'])],
                responses: [
                    204 => new Response('The tenant is suspended.'),
                ],
            ),
            input: false,
            output: false,
            read: false,
            deserialize: false,
            processor: SuspendTenantProcessor::class,
            extraProperties: ['problems' => [NotAUser::class, TenantNotFound::class, TenantStatusTransitionNotAllowed::class], 'audit' => AuditClassification::Write],
            name: 'suspend_tenant',
        ),
        new Delete(
            uriTemplate: '/cell/tenants/{id}/suspension',
            uriVariables: ['id'],
            requirements: ['id' => Requirement::ULID],
            description: 'Ends the suspension of the tenant.',
            openapi: new Operation(
                summary: 'Resume a suspended tenant.',
                description: 'The tenant is active again, and a workflow gives its users the access back that their memberships, groups and roles grant, within seconds. An active tenant stays as it is; when the workflow of its resumption was lost, another one takes its place.',
                parameters: [new Parameter('id', 'path', 'The id of the tenant.', true, schema: ['type' => 'string'])],
                responses: [
                    204 => new Response('The tenant is active.'),
                ],
            ),
            output: false,
            read: false,
            processor: ResumeTenantProcessor::class,
            extraProperties: ['problems' => [NotAUser::class, TenantNotFound::class, TenantStatusTransitionNotAllowed::class], 'audit' => AuditClassification::Write],
            name: 'resume_tenant',
        ),
    ],
)]
final readonly class TenantSuspensionResource
{
    public function __construct(
        public string $id,
    ) {}
}
