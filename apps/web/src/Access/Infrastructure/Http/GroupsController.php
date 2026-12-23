<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * The groups of the tenant of the URL.
 */
#[AsController]
#[Route('/t/{tenant}/groups', name: 'access_groups', methods: ['GET'])]
final readonly class GroupsController
{
    public function __construct(
        private Environment $twig,
        private CurrentTenant $tenant,
        private GroupPages $pages,
    ) {}

    public function __invoke(): Response
    {
        return new Response($this->twig->render('access/groups.html.twig', [
            'tenant' => $this->tenant->get(),
            'breadcrumbs' => $this->pages->breadcrumbs(),
        ]));
    }
}
