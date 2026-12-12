<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Platform\Tenancy\Exception\TenantNotAvailable;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers with the tenant of the context, or with the exception that reading it threw.
 */
final readonly class ProbeController
{
    public function __construct(
        private TenantContext $context,
    ) {}

    public function tenant(): Response
    {
        try {
            return new Response('tenant ' . $this->context->tenantId()->toString());
        } catch (TenantNotAvailable $exception) {
            return new Response($exception::class . ': ' . $exception->getMessage());
        }
    }

    #[TenantLess(reason: 'The probe of a tenant-less method.')]
    public function tenantLess(): Response
    {
        return $this->tenant();
    }
}
