<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\Response;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantLastOwner;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Platform\Tenancy\Exception\TenantDeleting;
use GardenManager\Platform\Tenancy\Exception\TenantProvisioning;
use GardenManager\Platform\Tenancy\Exception\TenantProvisioningFailed;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The membership of the principal in one of their tenants. The answer has no body.
 */
#[TenantLess(reason: 'A user leaves a suspended tenant too, which the gate of a tenant refuses.')]
#[ApiResource(
    shortName: 'MyMembership',
    operations: [
        new Delete(
            uriTemplate: '/me/tenants/{id}',
            uriVariables: ['id'],
            requirements: ['id' => Requirement::ULID],
            description: 'Ends the membership of the caller in the tenant.',
            openapi: new Operation(
                summary: 'Leave a tenant.',
                description: 'The caller leaves every group of the tenant, loses every role in it and is refused at their next request of the tenant, unless they administer its organization; the open invitation for the address of their account is revoked. The last owner stays. A suspended tenant can be left, one that is being set up or deleted cannot. A tenant the caller is no member of and one that does not exist answer alike.',
                parameters: [new Parameter('id', 'path', 'The id of the tenant.', true, schema: ['type' => 'string'])],
                responses: [
                    204 => new Response('The caller is no member of the tenant.'),
                ],
            ),
            output: false,
            read: false,
            processor: LeaveTenantProcessor::class,
            extraProperties: ['problems' => [NotAUser::class, MembershipNotFound::class, TenantLastOwner::class, TenantProvisioning::class, TenantProvisioningFailed::class, TenantDeleting::class, 503], 'audit' => AuditClassification::Write],
            name: 'leave_tenant',
        ),
    ],
)]
final readonly class MyMembershipResource
{
    public function __construct(
        public string $id,
    ) {}
}
