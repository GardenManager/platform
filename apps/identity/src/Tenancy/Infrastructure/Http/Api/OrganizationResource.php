<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use DateTimeInterface;
use GardenManager\Identity\Tenancy\Application\Dto\CreateOrganizationInput;
use GardenManager\Identity\Tenancy\Application\View\OrganizationView;
use GardenManager\Identity\Tenancy\Domain\Exception\EmailNotVerified;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationCreationNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Exception\SelfSignUpDisabled;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;

/**
 * An organization, which owns tenants. Signing up answers the personal organization of the principal.
 */
#[TenantLess(reason: 'An organization is not tenant data: it owns tenants.')]
#[ApiResource(
    shortName: 'Organization',
    operations: [
        new Post(
            uriTemplate: '/organizations',
            input: CreateOrganizationInput::class,
            processor: CreateOrganizationProcessor::class,
            extraProperties: ['problems' => [OrganizationCreationNotAllowed::class, EmailNotVerified::class, ...GetCurrentUserQuery::PROBLEMS], 'audit' => AuditClassification::Write],
        ),
        new Post(
            uriTemplate: '/me/sign-up',
            status: 200,
            description: 'Creates the personal organization of the principal and its tenant, unless it has one, and answers the organization.',
            input: false,
            processor: SignUpProcessor::class,
            extraProperties: ['problems' => [SelfSignUpDisabled::class, EmailNotVerified::class, ...GetCurrentUserQuery::PROBLEMS], 'audit' => AuditClassification::Write],
            name: 'sign_up',
        ),
    ],
)]
final readonly class OrganizationResource
{
    public function __construct(
        public string $id,
        public string $name,
        public bool $personal,
        public string $createdAt,
    ) {}

    public static function fromView(OrganizationView $view): self
    {
        return new self((string) $view->id, $view->name, $view->personal, $view->createdAt->format(DateTimeInterface::RFC3339));
    }
}
