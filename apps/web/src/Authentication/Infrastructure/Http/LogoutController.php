<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The route of the logout, which the firewall answers with EndSessionOnLogout after its CSRF check.
 */
#[AsController]
#[Route('/logout', name: 'authentication_logout', methods: ['POST'])]
#[TenantLess(reason: 'A logout ends the session, whatever tenant it is in.')]
final readonly class LogoutController
{
    public function __invoke(): Response
    {
        throw new LogicException('The firewall answers the logout.');
    }
}
