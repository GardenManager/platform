<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Web\Shell\Application\View\Breadcrumb;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;
use Twig\Environment;

/**
 * Where a user waits for a tenant they created or signed up for: the page looks again by itself and enters the tenant once
 * it is active, or says that it could not be set up.
 */
#[AsController]
#[Route('/tenants/{id}/pending', name: 'tenancy_tenant_pending', requirements: ['id' => Requirement::ULID], methods: ['GET'])]
#[TenantLess(reason: 'A tenant that is not active lets nobody in.')]
final readonly class PendingTenantController
{
    public function __construct(
        private Environment $twig,
        private PendingTenants $pending,
        private UrlGeneratorInterface $urls,
    ) {}

    public function __invoke(string $id): Response
    {
        $next = $this->pending->next(Ulid::fromString($id));
        if ($next instanceof Response) {
            return $next;
        }

        return new Response($this->twig->render('tenancy/pending.html.twig', [
            'tenant' => $next,
            'breadcrumbs' => [
                new Breadcrumb(new TranslatableMessage('breadcrumb.home', domain: 'tenancy'), $this->urls->generate('home_landing')),
                new Breadcrumb(new TranslatableMessage('breadcrumb.tenant', ['name' => $next->name], 'tenancy')),
            ],
        ]));
    }
}
