<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\MemberApi;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * The members of the tenant of the URL. Past the last member of a later page it starts again at the first.
 */
#[AsController]
#[Route('/t/{tenant}/members', name: 'access_members', methods: ['GET'])]
final readonly class MembersController
{
    public function __construct(
        private Environment $twig,
        private MemberApi $api,
        private CurrentTenant $tenant,
        private MemberPages $pages,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request): Response
    {
        $cursor = AccessPages::cursor($request);
        if (null !== $cursor && [] === $this->api->members($this->tenant->get()->id, $cursor)->items) {
            return $this->access->redirect($request, $this->pages->list());
        }

        return new Response($this->twig->render('access/members.html.twig', [
            'tenant' => $this->tenant->get(),
            'breadcrumbs' => $this->pages->breadcrumbs(),
        ]));
    }
}
