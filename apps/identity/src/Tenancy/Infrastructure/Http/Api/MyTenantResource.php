<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\View\MyTenantView;

/**
 * A tenant that the principal reaches, as GET /v1/me/tenants lists it: $access is member through a membership of it,
 * organization-admin only as an admin of its organization.
 */
final readonly class MyTenantResource
{
    public function __construct(
        public string $id,
        public string $name,
        public string $status,
        public string $access,
    ) {}

    public static function fromView(MyTenantView $view): self
    {
        return new self((string) $view->id, $view->name, $view->status, $view->access);
    }
}
