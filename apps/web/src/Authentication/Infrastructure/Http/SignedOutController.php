<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Web\Authentication\Infrastructure\Security\SignedOut;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * Where a logout ends, by way of the provider or without it, and where the other tabs of the browser go. It shows only
 * with the state of a logout of this browser; without it, or for a user who signed in again, it leads to the landing
 * page.
 */
#[AsController]
#[Route('/signed-out', name: 'authentication_signed_out', methods: ['GET'])]
#[TenantLess(reason: 'Nobody is signed in, so there is no tenant.')]
final readonly class SignedOutController
{
    public function __construct(
        private Environment $twig,
        private Security $security,
        private UrlGeneratorInterface $urls,
    ) {}

    public function __invoke(Request $request): Response
    {
        $signedOut = SignedOut::of($request);
        if (true !== $signedOut?->isNamedBy($request->query->get('state')) || $this->security->isGranted('IS_AUTHENTICATED')) {
            return new RedirectResponse($this->urls->generate('home_landing'));
        }

        return new Response($this->twig->render('authentication/signed_out.html.twig', ['at_provider' => $signedOut->atProvider]), headers: ['Cache-Control' => 'no-store']);
    }
}
