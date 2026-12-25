<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use GardenManager\Identity\Tenancy\Application\Dto\CreateTenantInput;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * A tenant of an organization, as it was created.
 */
#[TenantLess(reason: 'A tenant is created outside any tenant, since it does not exist yet.')]
#[ApiResource(
    shortName: 'Tenant',
    operations: [
        new Post(
            uriTemplate: '/organizations/{organizationId}/tenants',
            uriVariables: ['organizationId'],
            requirements: ['organizationId' => Requirement::ULID],
            input: CreateTenantInput::class,
            processor: CreateTenantProcessor::class,
            extraProperties: ['problems' => [OrganizationNotFound::class, ...GetCurrentUserQuery::PROBLEMS], 'audit' => AuditClassification::Write],
        ),
    ],
)]
final readonly class TenantResource
{
    public function __construct(
        public string $id,
        public string $organizationId,
        public string $name,
        #[ApiProperty(description: 'Always provisioning: the tenant takes requests once its status among the tenants of the principal is active.', schema: ['type' => 'string', 'enum' => [TenantStatus::Provisioning->value]])]
        public string $status,
    ) {}
}
