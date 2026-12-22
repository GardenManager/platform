<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Table;

use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\DesignSystem\Application\Query\TableSource;
use GardenManager\Web\DesignSystem\Application\View\Column;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use GardenManager\Web\Tenancy\Application\Query\TenancyApi;
use GardenManager\Web\Tenancy\Application\View\MyTenant;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The tenants of the user, of their memberships and of the organizations they administer, in the order of their ids,
 * which is the only order GET /v1/me/tenants knows.
 */
#[AsTaggedItem('tenancy.my_tenants')]
final readonly class MyTenantsTable implements TableSource
{
    public function __construct(
        private TenancyApi $api,
    ) {}

    public function caption(): TranslatableInterface
    {
        return new TranslatableMessage('tenant.list.caption', domain: 'tenancy');
    }

    public function columns(): array
    {
        return [
            new Column('name', new TranslatableMessage('tenant.name.label', domain: 'tenancy')),
            new Column('status', new TranslatableMessage('tenant.status.label', domain: 'tenancy')),
            new Column('access', new TranslatableMessage('tenant.access.label', domain: 'tenancy')),
        ];
    }

    public function defaultSort(): Sort
    {
        return new Sort('name');
    }

    public function page(Sort $sort, ?string $cursor, array $parameters): CursorPage
    {
        $tenants = $this->api->myTenants($cursor);

        return new CursorPage(
            array_map(static fn(MyTenant $tenant): array => ['id' => (string) $tenant->id, 'name' => $tenant->name, 'status' => $tenant->status, 'access' => $tenant->access], $tenants->items),
            $tenants->next,
            $tenants->previous,
        );
    }
}
