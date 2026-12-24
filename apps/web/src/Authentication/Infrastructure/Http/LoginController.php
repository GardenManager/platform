<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Web\Authentication\Infrastructure\Security\ExpiredLogin;
use GardenManager\Web\Authentication\Infrastructure\Security\LoginEntryPoint;
use GardenManager\Web\Authentication\Infrastructure\Security\SessionLoginReturn;
use GardenManager\Web\Authentication\Infrastructure\Security\SignedOut;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Starts the login at the provider and returns to `target`, a path of web, after it, as a page that was asked for; a
 * signed-in user goes there at once. A `target` that is not a path of web is ignored. With `expired=1`, as the Stimulus
 * controller session-expiry asks, the page tells the user that the session expired; after a logout of the browser it
 * leads to the signed-out page instead, so that a tab left open signs nobody in again.
 */
#[AsController]
#[Route('/login', name: 'authentication_login', methods: ['GET'])]
#[TenantLess(reason: 'Signing in comes before a tenant is chosen.')]
final readonly class LoginController
{
    use TargetPathTrait;

    public function __construct(
        #[Autowire(service: 'security.authenticator.oidc_login.' . LoginEntryPoint::FIREWALL)]
        private AuthenticationEntryPointInterface $login,
        private Security $security,
        private UrlGeneratorInterface $urls,
    ) {}

    public function __invoke(Request $request): Response
    {
        $target = self::target($request->query->get('target'));
        $expired = '1' === $request->query->get('expired');
        if ($this->security->isGranted('IS_AUTHENTICATED')) {
            if ($expired) {
                ExpiredLogin::tell($request->getSession());
            }

            return new RedirectResponse($target ?? $this->urls->generate('home_landing'));
        }
        $signedOut = SignedOut::of($request);
        if ($expired && null !== $signedOut) {
            return new RedirectResponse($this->urls->generate('authentication_signed_out', ['state' => $signedOut->state]));
        }
        if ($expired) {
            ExpiredLogin::mark($request->getSession());
        }
        if (null !== $target) {
            $this->saveTargetPath($request->getSession(), LoginEntryPoint::FIREWALL, $target);
            SessionLoginReturn::request($request->getSession(), $target);
        } else {
            SessionLoginReturn::forget($request->getSession());
        }

        return $this->login->start($request);
    }

    /**
     * $value when it is a path of web with an optional query: it starts with one slash and has no backslash or control
     * character, which a browser could read as another host.
     */
    private static function target(mixed $value): ?string
    {
        if (!is_string($value) || 1 !== preg_match('#^/(?![/\\\\])[^\\\\\x00-\x1F\x7F]*$#D', $value) || str_contains($value, '#')) {
            return null;
        }

        return $value;
    }
}
