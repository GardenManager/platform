<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Shell\Application\View\Breadcrumb;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use GardenManager\Web\Tenancy\Application\Query\TenantPermissions;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * What the pages of the members, the invitations, the groups and the roles share: their URLs in the tenant of the page, their breadcrumbs,
 * and the redirect after a form, with a toast.
 */
final readonly class AccessPages
{
    public function __construct(
        private CurrentTenant $tenant,
        private TenantPermissions $permissions,
        private UrlGeneratorInterface $urls,
    ) {}

    /**
     * @param array<string, string> $parameters besides the tenant
     */
    public function url(string $route, array $parameters = []): string
    {
        return $this->urls->generate($route, ['tenant' => (string) $this->tenant->get()->id, ...$parameters]);
    }

    /**
     * The URL of a page that shows only to who holds the permission, after an action that may have taken it from the user:
     * without it, the members, and without those the tenant.
     */
    public function stillAllowed(string $permission, string $url): string
    {
        return match (true) {
            $this->permissions->holds($permission) => $url,
            $this->permissions->holds('can_view_members') => $this->url('access_members'),
            default => $this->url('home_tenant'),
        };
    }

    /**
     * The tenant, the list and, for a page of one of its items or below it, the item and the page.
     *
     * @return non-empty-list<Breadcrumb>
     */
    public function breadcrumbs(Breadcrumb $list, ?Breadcrumb $item = null, ?TranslatableMessage $page = null): array
    {
        $breadcrumbs = [new Breadcrumb(new TranslatableMessage('breadcrumb.tenant', ['name' => $this->tenant->get()->name], 'access'), $this->url('home_tenant'))];
        $breadcrumbs[] = null === $item && null === $page ? new Breadcrumb($list->label) : $list;
        if (null !== $item) {
            $breadcrumbs[] = null === $page ? new Breadcrumb($item->label) : $item;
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

    public static function toast(Request $request, string $type, TranslatableInterface $message): void
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $message);
        }
    }
}
