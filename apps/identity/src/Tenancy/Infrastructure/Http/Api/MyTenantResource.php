<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\View\MyTenantView;

/**
 * A tenant in which the principal has a membership, as GET /v1/me/tenants lists it.
 */
final readonly class MyTenantResource
{
    public function __construct(
        public string $id,
        public string $name,
        public string $status,
    ) {}

    public static function fromView(MyTenantView $view): self
    {
        return new self((string) $view->id, $view->name, $view->status);
    }
}
