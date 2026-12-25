<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use GardenManager\Identity\Tenancy\Application\View\MyTenantsView;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantAccess;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;

/**
 * A page of the tenants that the principal reaches, through a membership or as an admin of their organization, with the
 * opaque cursors of the next and the previous page, null at the ends.
 */
#[TenantLess(reason: 'The tenants of a user span tenants.')]
#[ApiResource(
    shortName: 'MyTenants',
    operations: [
        new Get(
            uriTemplate: '/me/tenants',
            description: 'A page of the tenants that the principal reaches, through a membership or as an admin of their organization, in the order of their ids.',
            provider: MyTenantsProvider::class,
            parameters: ['cursor' => new QueryParameter(
                schema: ['type' => 'string'],
                description: 'The next or previous cursor of a page; the first page without it.',
                required: false,
            )],
            extraProperties: ['problems' => [NotAUser::class], 'audit' => new RouteAudit(AuditClassification::NotAudited, reason: 'The tenants are those of the caller, which web reads for every page.')],
            name: 'my_tenants',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class MyTenantsResource
{
    /** The name of the list in its cursors. */
    public const string LIST = 'tenants';

    /**
     * @param list<MyTenantResource> $items
     */
    public function __construct(
        #[ApiProperty(schema: [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string'],
                    'name' => ['type' => 'string'],
                    'status' => ['type' => 'string', 'enum' => [
                        TenantStatus::Provisioning->value,
                        TenantStatus::Failed->value,
                        TenantStatus::Active->value,
                        TenantStatus::Suspended->value,
                        TenantStatus::Deleting->value,
                    ]],
                    'access' => ['type' => 'string', 'enum' => [
                        TenantAccess::Member->value,
                        TenantAccess::OrganizationAdmin->value,
                    ]],
                ],
                'required' => ['id', 'name', 'status', 'access'],
            ],
        ])]
        public array $items,
        public ?string $next,
        public ?string $previous,
    ) {}

    public static function fromView(MyTenantsView $view): self
    {
        return new self(
            array_map(MyTenantResource::fromView(...), $view->items),
            null === $view->nextAfter ? null : IdCursor::after(self::LIST, $view->nextAfter),
            null === $view->previousBefore ? null : IdCursor::before(self::LIST, $view->previousBefore),
        );
    }
}
