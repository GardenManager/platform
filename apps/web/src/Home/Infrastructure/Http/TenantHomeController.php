<?php

declare(strict_types=1);

namespace GardenManager\Web\Home\Infrastructure\Http;

use GardenManager\Web\Identity\Application\Query\IdentityApi;
use GardenManager\Web\Shell\Application\View\Breadcrumb;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;
use Twig\Environment;

/**
 * The home page of a tenant, which a login enters: its name and the name that identity keeps for the user.
 */
#[AsController]
#[Route('/t/{tenant}', name: 'home_tenant', methods: ['GET'])]
final readonly class TenantHomeController
{
    public function __construct(
        private Environment $twig,
        private IdentityApi $identity,
        private CurrentTenant $tenant,
    ) {}

    public function __invoke(): Response
    {
        $tenant = $this->tenant->get();

        return new Response($this->twig->render('home/tenant.html.twig', [
            'tenant' => $tenant,
            'name' => $this->identity->me()->name(),
            'breadcrumbs' => [new Breadcrumb(new TranslatableMessage('tenant.breadcrumb', ['name' => $tenant->name], 'home'))],
        ]));
    }
}
