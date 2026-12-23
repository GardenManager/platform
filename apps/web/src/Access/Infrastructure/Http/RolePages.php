<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\View\Role;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessTexts;
use GardenManager\Web\Shell\Application\View\Breadcrumb;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The URLs of the pages of the roles and their breadcrumbs.
 */
final readonly class RolePages
{
    public function __construct(
        private AccessPages $pages,
    ) {}

    public function list(): string
    {
        return $this->pages->url('access_roles');
    }

    public function role(Role $role): string
    {
        return $this->url('access_role', $role);
    }

    public function url(string $route, Role $role): string
    {
        return $this->pages->url($route, ['role' => (string) $role->named->id]);
    }

    /**
     * @return non-empty-list<Breadcrumb>
     */
    public function breadcrumbs(?Role $role = null, ?TranslatableMessage $page = null): array
    {
        return $this->pages->breadcrumbs(
            new Breadcrumb(new TranslatableMessage('role.list.title', domain: 'access'), $this->list()),
            null === $role ? null : new Breadcrumb(AccessTexts::role($role->named), $this->role($role)),
            $page,
        );
    }
}
