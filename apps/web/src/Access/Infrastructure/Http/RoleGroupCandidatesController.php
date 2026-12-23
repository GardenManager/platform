<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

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
 * The groups of the tenant of the URL that the role is not assigned to, to assign it. Past the last one of a later page it
 * starts again at the first.
 */
#[AsController]
#[Route('/t/{tenant}/roles/{role}/groups/assign', name: 'access_role_group_candidates', requirements: ['role' => Requirement::ULID], methods: ['GET'])]
final readonly class RoleGroupCandidatesController
{
    public function __construct(
        private Environment $twig,
        private RoleApi $api,
        private CurrentTenant $tenant,
        private RolePages $pages,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request, string $role): Response
    {
        $tenant = $this->tenant->get();
        $shown = $this->api->role($tenant->id, Ulid::fromString($role));
        $cursor = AccessPages::cursor($request);
        if (null !== $cursor && [] === $this->api->groupCandidates($tenant->id, $shown->named->id, $cursor)->items) {
            return $this->access->redirect($request, $this->pages->url('access_role_group_candidates', $shown));
        }
        $title = new TranslatableMessage('assignment.group.title', domain: 'access');

        return new Response($this->twig->render('access/assignee_candidates.html.twig', [
            'role' => $shown,
            'title' => $title,
            'source' => 'access.role_group_candidates',
            'parameters' => ['tenant' => (string) $tenant->id, 'role' => (string) $shown->named->id],
            'empty' => new TranslatableMessage('assignment.group.empty', domain: 'access'),
            'done_url' => $this->pages->role($shown),
            'breadcrumbs' => $this->pages->breadcrumbs($shown, $title),
        ]));
    }
}
