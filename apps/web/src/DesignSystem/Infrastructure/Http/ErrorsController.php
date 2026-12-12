<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Http;

use GardenManager\Platform\ApiClient\ApiClient;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Twig\Environment;

/**
 * The error demo: requests whose call of the demo API fails, as a page, a submission of Turbo, a Turbo Frame and a
 * Live table, and the failures of web itself. Development and tests only, without login.
 */
#[AsController]
#[When(env: 'dev')]
#[When(env: 'test')]
#[TenantLess(reason: 'The component gallery of the dev and test environments belongs to no tenant.')]
final readonly class ErrorsController
{
    public function __construct(
        private Environment $twig,
        #[Target('design_system.demo.client')]
        private HttpClientInterface $client,
    ) {}

    #[Route('/_components/errors', name: 'design_system_errors', methods: ['GET'], env: ['dev', 'test'])]
    public function show(): Response
    {
        return new Response($this->twig->render('design_system/errors.html.twig'));
    }

    /**
     * Calls v1/failures/<failure> of the demo API with the method of the request, which fails.
     */
    #[Route('/_components/errors/api/{failure}', name: 'design_system_errors_api', requirements: ['failure' => '[a-z-]+'], methods: ['GET', 'POST'], env: ['dev', 'test'])]
    public function api(Request $request, string $failure): Response
    {
        new ApiClient($this->client)->request($request->getMethod(), 'v1/failures/' . $failure);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/_components/errors/unexpected', name: 'design_system_errors_unexpected', methods: ['GET'], env: ['dev', 'test'])]
    public function unexpected(): never
    {
        throw new LogicException('The error demo fails in web.');
    }

    /**
     * A page that no user of the demo may see: a visitor signs in first, a signed-in user is denied.
     */
    #[Route('/_components/errors/denied', name: 'design_system_errors_denied', methods: ['GET'], env: ['dev', 'test'])]
    #[IsGranted('ROLE_DEMO_NOBODY')]
    public function denied(): Response
    {
        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
