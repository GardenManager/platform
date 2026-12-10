<?php

declare(strict_types=1);

namespace GardenManager\Web\Home\Infrastructure\Http;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * The page a user lands on after login.
 */
#[AsController]
#[Route('/', name: 'home_landing', methods: ['GET'])]
final readonly class LandingController
{
    public function __construct(
        private Environment $twig,
    ) {}

    public function __invoke(): Response
    {
        return new Response($this->twig->render('home/landing.html.twig'));
    }
}
