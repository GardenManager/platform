<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * Renders every installed kit component in the light and the dark theme, together with the app shell of
 * ShellController, which shows the provider, the trigger and the inset of the sidebar. Development and tests only,
 * without login.
 */
#[AsController]
#[When(env: 'dev')]
#[When(env: 'test')]
#[Route('/_components', name: 'design_system_components', methods: ['GET'], env: ['dev', 'test'])]
#[TenantLess(reason: 'The component gallery of the dev and test environments belongs to no tenant.')]
final readonly class ComponentsController
{
    public function __construct(
        private Environment $twig,
    ) {}

    public function __invoke(): Response
    {
        return new Response($this->twig->render('design_system/components.html.twig'));
    }
}
