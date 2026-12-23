<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Table;

use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\Access\Application\Query\RoleApi;
use GardenManager\Web\Access\Application\View\Role;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessTexts;
use GardenManager\Web\DesignSystem\Application\Query\TableSource;
use GardenManager\Web\DesignSystem\Application\View\Column;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The roles of the tenant that the page gives as the parameter tenant, the default roles first. A row holds the link to
 * its role.
 */
#[AsTaggedItem('access.roles')]
final readonly class RolesTable implements TableSource
{
    public function __construct(
        private RoleApi $api,
        private UrlGeneratorInterface $urls,
    ) {}

    public function caption(): TranslatableInterface
    {
        return new TranslatableMessage('role.list.caption', domain: 'access');
    }

    public function columns(): array
    {
        return [
            new Column('name', new TranslatableMessage('role.name.label', domain: 'access')),
            new Column('permissions', new TranslatableMessage('role.permissions.label', domain: 'access')),
        ];
    }

    public function defaultSort(): Sort
    {
        return new Sort('name');
    }

    public function page(Sort $sort, ?string $cursor, array $parameters): CursorPage
    {
        $tenant = Parameters::ulid($parameters, 'tenant');
        $roles = $this->api->roles($tenant, $cursor);

        return new CursorPage(
            array_map(fn(Role $role): array => [
                'name' => AccessTexts::role($role->named),
                'locked' => $role->isLocked(),
                'permissions' => array_map(AccessTexts::permission(...), $role->permissions),
                'url' => $this->urls->generate('access_role', ['tenant' => (string) $tenant, 'role' => (string) $role->named->id]),
            ], $roles->items),
            $roles->next,
            $roles->previous,
        );
    }
}
