<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Shell\Application\View\Breadcrumb;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The URLs of the pages of the invitations and their breadcrumbs.
 */
final readonly class InvitationPages
{
    public function __construct(
        private AccessPages $pages,
    ) {}

    /**
     * @param array<string, string> $query
     */
    public function list(array $query = []): string
    {
        return $this->pages->url('access_invitations', $query);
    }

    /**
     * The page of the open invitations on which the button of an action was.
     */
    public function listOf(Request $request): string
    {
        $cursor = AccessPages::cursor($request);

        return $this->list(null === $cursor ? [] : ['cursor' => $cursor]);
    }

    /**
     * @return non-empty-list<Breadcrumb>
     */
    public function breadcrumbs(?TranslatableMessage $page = null): array
    {
        return $this->pages->breadcrumbs(new Breadcrumb(new TranslatableMessage('invitation.list.title', domain: 'access'), $this->list()), page: $page);
    }
}
