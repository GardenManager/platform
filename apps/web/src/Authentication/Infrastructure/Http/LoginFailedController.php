<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * Where a failed login callback lands, for example an outdated state or an error of the provider, with a way to
 * start again. A user who is still signed in goes to the landing page instead.
 */
#[AsController]
#[Route('/login/failed', name: 'authentication_login_failed', methods: ['GET'])]
#[TenantLess(reason: 'Signing in comes before a tenant is chosen.')]
final readonly class LoginFailedController
{
    public function __construct(
        private Environment $twig,
        private Security $security,
        private UrlGeneratorInterface $urls,
    ) {}

    public function __invoke(): Response
    {
        if ($this->security->isGranted('IS_AUTHENTICATED')) {
            return new RedirectResponse($this->urls->generate('home_landing'));
        }

        return new Response($this->twig->render('authentication/login_failed.html.twig'));
    }
}
