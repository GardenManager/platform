<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Http;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * Where a failed login callback lands, for example an outdated state or an error of the provider, with a way to
 * start again.
 */
#[AsController]
#[Route('/login/failed', name: 'authentication_login_failed', methods: ['GET'])]
final readonly class LoginFailedController
{
    public function __construct(
        private Environment $twig,
    ) {}

    public function __invoke(): Response
    {
        return new Response($this->twig->render('authentication/login_failed.html.twig'));
    }
}
