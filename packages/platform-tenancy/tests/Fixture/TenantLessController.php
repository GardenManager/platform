<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\HttpFoundation\Response;

#[TenantLess(reason: 'The probe of a tenant-less class.')]
final readonly class TenantLessController
{
    public function __invoke(): Response
    {
        return new Response('tenant-less');
    }

    #[TenantLess(reason: 'The probe of a tenant-less method of a tenant-less class.')]
    public function method(): Response
    {
        return new Response('tenant-less');
    }
}
