<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\GroupApi;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;
use Twig\Environment;

/**
 * The members of the tenant of the URL who are not in the group, to put them into it. The page of the table is read
 * first: past the last candidate of a later page it starts again at the first.
 */
#[AsController]
#[Route('/t/{tenant}/groups/{group}/members/add', name: 'access_group_candidates', requirements: ['group' => Requirement::ULID], methods: ['GET'])]
final readonly class GroupCandidatesController
{
    public function __construct(
        private Environment $twig,
        private GroupApi $api,
        private CurrentTenant $tenant,
        private GroupPages $pages,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request, string $group): Response
    {
        $tenant = $this->tenant->get();
        $shown = $this->api->group($tenant->id, Ulid::fromString($group));
        $cursor = AccessPages::cursor($request);
        if (null !== $cursor && [] === $this->api->candidates($tenant->id, $shown->id, $cursor)->items) {
            return $this->access->redirect($request, $this->pages->url('access_group_candidates', $shown));
        }

        return new Response($this->twig->render('access/group_candidates.html.twig', [
            'tenant' => $tenant,
            'group' => $shown,
            'group_url' => $this->pages->group($shown),
            'breadcrumbs' => $this->pages->breadcrumbs($shown, new TranslatableMessage('member.add.title', domain: 'access')),
        ]));
    }
}
