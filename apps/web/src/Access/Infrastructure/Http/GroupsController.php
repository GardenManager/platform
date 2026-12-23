<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\GroupApi;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * The groups of the tenant of the URL. Past the last group of a later page it starts again at the first.
 */
#[AsController]
#[Route('/t/{tenant}/groups', name: 'access_groups', methods: ['GET'])]
final readonly class GroupsController
{
    public function __construct(
        private Environment $twig,
        private GroupApi $api,
        private CurrentTenant $tenant,
        private GroupPages $pages,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request): Response
    {
        $cursor = AccessPages::cursor($request);
        if (null !== $cursor && [] === $this->api->groups($this->tenant->get()->id, $cursor)->items) {
            return $this->access->redirect($request, $this->pages->list());
        }

        return new Response($this->twig->render('access/groups.html.twig', [
            'tenant' => $this->tenant->get(),
            'breadcrumbs' => $this->pages->breadcrumbs(),
        ]));
    }
}
