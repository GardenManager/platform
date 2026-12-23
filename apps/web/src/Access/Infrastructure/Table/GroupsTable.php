<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Table;

use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\Access\Application\Query\GroupApi;
use GardenManager\Web\Access\Application\View\Group;
use GardenManager\Web\DesignSystem\Application\Query\TableSource;
use GardenManager\Web\DesignSystem\Application\View\Column;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The groups of the tenant that the page gives as the parameter tenant, in the order of their ids, the only order
 * identity knows. A row holds the link to its group.
 */
#[AsTaggedItem('access.groups')]
final readonly class GroupsTable implements TableSource
{
    public function __construct(
        private GroupApi $api,
        private UrlGeneratorInterface $urls,
    ) {}

    public function caption(): TranslatableInterface
    {
        return new TranslatableMessage('group.list.caption', domain: 'access');
    }

    public function columns(): array
    {
        return [
            new Column('name', new TranslatableMessage('group.name.label', domain: 'access')),
            new Column('description', new TranslatableMessage('group.description.label', domain: 'access')),
            new Column('memberCount', new TranslatableMessage('group.members.label', domain: 'access')),
        ];
    }

    public function defaultSort(): Sort
    {
        return new Sort('name');
    }

    public function page(Sort $sort, ?string $cursor, array $parameters): CursorPage
    {
        $tenant = Parameters::ulid($parameters, 'tenant');
        $groups = $this->api->groups($tenant, $cursor);

        return new CursorPage(
            array_map(fn(Group $group): array => [
                'id' => (string) $group->id,
                'name' => $group->name,
                'description' => $group->description,
                'memberCount' => $group->memberCount,
                'url' => $this->urls->generate('access_group', ['tenant' => (string) $tenant, 'group' => (string) $group->id]),
            ], $groups->items),
            $groups->next,
            $groups->previous,
        );
    }
}
