<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Table;

use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\Access\Application\Query\RoleApi;
use GardenManager\Web\Access\Application\View\Group;
use GardenManager\Web\DesignSystem\Application\Query\TableSource;
use GardenManager\Web\DesignSystem\Application\View\Column;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The groups of the tenant that the role is not assigned to, both of which the page gives as parameters. A row holds the
 * URL that assigns the role and returns to this page of the list.
 */
#[AsTaggedItem('access.role_group_candidates')]
final readonly class RoleGroupCandidatesTable implements TableSource
{
    public function __construct(
        private RoleApi $api,
        private UrlGeneratorInterface $urls,
    ) {}

    public function caption(): TranslatableInterface
    {
        return new TranslatableMessage('assignment.group.caption', domain: 'access');
    }

    public function columns(): array
    {
        return [
            new Column('name', new TranslatableMessage('group.name.label', domain: 'access')),
            new Column('memberCount', new TranslatableMessage('group.members.label', domain: 'access')),
        ];
    }

    public function defaultSort(): Sort
    {
        return new Sort('name');
    }

    public function page(Sort $sort, ?string $cursor, array $parameters): CursorPage
    {
        [$tenant, $role] = [Parameters::ulid($parameters, 'tenant'), Parameters::ulid($parameters, 'role')];
        $groups = $this->api->groupCandidates($tenant, $role, $cursor);

        return new CursorPage(
            array_map(fn(Group $group): array => [
                'id' => (string) $group->id,
                'name' => $group->name,
                'memberCount' => $group->memberCount,
                'actionUrl' => $this->urls->generate('access_role_group_assign', ['tenant' => (string) $tenant, 'role' => (string) $role, 'group' => (string) $group->id, ...(null === $cursor ? [] : ['cursor' => $cursor])]),
            ], $groups->items),
            $groups->next,
            $groups->previous,
        );
    }
}
