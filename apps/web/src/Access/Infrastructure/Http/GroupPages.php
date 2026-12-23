<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\View\Group;
use GardenManager\Web\Shell\Application\View\Breadcrumb;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The URLs of the pages of the groups and their breadcrumbs.
 */
final readonly class GroupPages
{
    public function __construct(
        private AccessPages $pages,
    ) {}

    public function list(): string
    {
        return $this->pages->url('access_groups');
    }

    public function group(Group $group): string
    {
        return $this->url('access_group', $group);
    }

    public function url(string $route, Group $group): string
    {
        return $this->pages->url($route, ['group' => (string) $group->id]);
    }

    /**
     * @return non-empty-list<Breadcrumb>
     */
    public function breadcrumbs(?Group $group = null, ?TranslatableMessage $page = null): array
    {
        return $this->pages->breadcrumbs(
            new Breadcrumb(new TranslatableMessage('group.list.title', domain: 'access'), $this->list()),
            null === $group ? null : new Breadcrumb(new TranslatableMessage('breadcrumb.group', ['name' => $group->name], 'access'), $this->group($group)),
            $page,
        );
    }
}
