<?php

declare(strict_types=1);

namespace GardenManager\Web\Home\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Web\Identity\Application\Query\IdentityApi;
use GardenManager\Web\Shell\Application\View\Breadcrumb;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;
use Twig\Environment;

/**
 * The page a user lands on after login, with the name that identity keeps for them.
 */
#[AsController]
#[Route('/', name: 'home_landing', methods: ['GET'])]
#[TenantLess(reason: 'The landing page comes before a tenant is chosen.')]
final readonly class LandingController
{
    public function __construct(
        private Environment $twig,
        private IdentityApi $identity,
    ) {}

    public function __invoke(): Response
    {
        return new Response($this->twig->render('home/landing.html.twig', [
            'name' => $this->identity->me()->name(),
            'breadcrumbs' => [new Breadcrumb(new TranslatableMessage('navigation.landing', domain: 'home'))],
        ]));
    }
}
