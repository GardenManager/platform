<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Table;

use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\Access\Application\Query\RoleApi;
use GardenManager\Web\Access\Application\View\Role;
use GardenManager\Web\Access\Infrastructure\Http\AssigneeOfRoute;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessTexts;
use GardenManager\Web\DesignSystem\Application\Query\TableSource;
use GardenManager\Web\DesignSystem\Application\View\Column;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The roles of the tenant that are not assigned to the member or the group, which the page gives as the parameter user or
 * group. A row holds the URL that assigns its role and returns to this page of the list.
 */
#[AsTaggedItem('access.role_candidates')]
final readonly class RoleCandidatesTable implements TableSource
{
    public function __construct(
        private RoleApi $api,
        private UrlGeneratorInterface $urls,
    ) {}

    public function caption(): TranslatableInterface
    {
        return new TranslatableMessage('assignment.role.caption', domain: 'access');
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
        $user = $parameters['user'] ?? null;
        $assignee = null === $user ? Parameters::ulid($parameters, 'group') : Uuid::fromString($user);
        $roles = $this->api->unassigned($tenant, $assignee, $cursor);
        [$route, $of] = $assignee instanceof Ulid ? ['access_role_group_assign', ['group' => (string) $assignee]] : ['access_role_member_assign', ['user' => $assignee->toRfc4122()]];

        return new CursorPage(
            array_map(fn(Role $role): array => [
                'id' => (string) $role->named->id,
                'name' => AccessTexts::role($role->named),
                'permissions' => array_map(AccessTexts::permission(...), $role->permissions),
                'actionUrl' => $this->urls->generate($route, ['tenant' => (string) $tenant, 'role' => (string) $role->named->id, ...$of, ...AssigneeOfRoute::ORIGIN, ...(null === $cursor ? [] : ['cursor' => $cursor])]),
            ], $roles->items),
            $roles->next,
            $roles->previous,
        );
    }
}
