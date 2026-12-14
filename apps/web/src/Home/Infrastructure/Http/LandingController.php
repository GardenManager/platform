<?php

declare(strict_types=1);

namespace GardenManager\Web\Home\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Web\Identity\Application\Query\IdentityApi;
use GardenManager\Web\Shell\Application\View\Breadcrumb;
use GardenManager\Web\Tenancy\Application\Query\TenancyApi;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Twig\Environment;

/**
 * The page a user lands on after login, unless the login enters a tenant: the name that identity keeps for them and
 * their tenants, to choose one. A user without a tenant goes to the onboarding.
 */
#[AsController]
#[Route('/', name: 'home_landing', methods: ['GET'])]
#[TenantLess(reason: 'The landing page is where a tenant is chosen.')]
final readonly class LandingController
{
    public function __construct(
        private Environment $twig,
        private IdentityApi $identity,
        private TenancyApi $tenancy,
        private UrlGeneratorInterface $urls,
        #[Autowire(param: 'tenancy.self_signup')]
        private bool $selfSignUp,
    ) {}

    public function __invoke(): Response
    {
        if ([] === $this->tenancy->myTenants()->items) {
            return new RedirectResponse($this->urls->generate('tenancy_onboarding'));
        }

        return new Response($this->twig->render('home/landing.html.twig', [
            'name' => $this->identity->me()->name(),
            'can_create_organization' => $this->selfSignUp,
            'breadcrumbs' => [new Breadcrumb(new TranslatableMessage('navigation.landing', domain: 'home'))],
        ]));
    }
}
