<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\View\Group;
use GardenManager\Web\Shell\Application\View\Breadcrumb;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * What the pages of the groups share: their URLs in the tenant of the page, their breadcrumbs, and the redirect after a
 * form, with a toast.
 */
final readonly class GroupPages
{
    public function __construct(
        private CurrentTenant $tenant,
        private UrlGeneratorInterface $urls,
    ) {}

    public function list(): string
    {
        return $this->url('access_groups');
    }

    public function group(Group $group): string
    {
        return $this->url('access_group', $group);
    }

    public function url(string $route, ?Group $group = null): string
    {
        return $this->urls->generate($route, ['tenant' => (string) $this->tenant->get()->id, ...(null === $group ? [] : ['group' => (string) $group->id])]);
    }

    /**
     * The tenant, the groups and, for a page of a group or below it, the group.
     *
     * @return non-empty-list<Breadcrumb>
     */
    public function breadcrumbs(?Group $group = null, ?TranslatableMessage $page = null): array
    {
        $tenant = $this->tenant->get();
        $breadcrumbs = [
            new Breadcrumb(new TranslatableMessage('breadcrumb.tenant', ['name' => $tenant->name], 'access'), $this->urls->generate('home_tenant', ['tenant' => (string) $tenant->id])),
            new Breadcrumb(new TranslatableMessage('group.list.title', domain: 'access'), null === $group && null === $page ? null : $this->list()),
        ];
        if (null !== $group) {
            $breadcrumbs[] = new Breadcrumb(new TranslatableMessage('breadcrumb.group', ['name' => $group->name], 'access'), null === $page ? null : $this->group($group));
        }
        if (null !== $page) {
            $breadcrumbs[] = new Breadcrumb($page);
        }

        return $breadcrumbs;
    }

    /**
     * The cursor of the page of the list that the page shows, or null for the first.
     */
    public static function cursor(Request $request): ?string
    {
        $cursor = $request->query->all()['cursor'] ?? null;

        return is_string($cursor) && '' !== $cursor ? $cursor : null;
    }

    public function redirect(Request $request, string $url, ?TranslatableMessage $success = null): RedirectResponse
    {
        if (null !== $success) {
            self::toast($request, 'success', $success);
        }

        return new RedirectResponse($url, Response::HTTP_SEE_OTHER);
    }

    public static function toast(Request $request, string $type, TranslatableMessage $message): void
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $message);
        }
    }
}
