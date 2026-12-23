<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\GroupApi;
use GardenManager\Web\Access\Application\Query\RoleApi;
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
 * The roles of the tenant of the URL that are not assigned to the group, to assign them. Past the last one of a later page
 * it starts again at the first.
 */
#[AsController]
#[Route('/t/{tenant}/groups/{group}/roles/assign', name: 'access_group_role_candidates', requirements: ['group' => Requirement::ULID], methods: ['GET'])]
final readonly class GroupRoleCandidatesController
{
    public function __construct(
        private Environment $twig,
        private GroupApi $groups,
        private RoleApi $api,
        private CurrentTenant $tenant,
        private GroupPages $pages,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request, string $group): Response
    {
        $tenant = $this->tenant->get();
        $shown = $this->groups->group($tenant->id, Ulid::fromString($group));
        $cursor = AccessPages::cursor($request);
        if (null !== $cursor && [] === $this->api->unassigned($tenant->id, $shown->id, $cursor)->items) {
            return $this->access->redirect($request, $this->pages->url('access_group_role_candidates', $shown));
        }

        return new Response($this->twig->render('access/role_candidates.html.twig', [
            'assignee' => $shown->name,
            'parameters' => ['tenant' => (string) $tenant->id, 'group' => (string) $shown->id],
            'done' => new TranslatableMessage('assignment.done.group', domain: 'access'),
            'done_url' => $this->pages->group($shown),
            'breadcrumbs' => $this->pages->breadcrumbs($shown, new TranslatableMessage('assignment.role.title', domain: 'access')),
        ]));
    }
}
