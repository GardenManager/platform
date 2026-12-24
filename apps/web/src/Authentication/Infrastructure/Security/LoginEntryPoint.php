<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Web\Shell\Application\Query\TurboRequest;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Where a request without a login goes. A request that Turbo or a Live Component fetches is a 401 with the header
 * Login-Required, which the Stimulus controller session-expiry turns into a login of the whole page; the firewall does
 * not keep its URL to return to. Any other request starts the login at the provider.
 */
final readonly class LoginEntryPoint implements AuthenticationEntryPointInterface
{
    use TargetPathTrait;

    public const string MARKER = 'Login-Required';
    public const string FIREWALL = 'main';

    public function __construct(
        #[Autowire(service: 'security.authenticator.oidc_login.' . self::FIREWALL)]
        private AuthenticationEntryPointInterface $login,
    ) {}

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        if (!TurboRequest::isFetched($request)) {
            return $this->login->start($request, $authException);
        }
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $this->removeTargetPath($request->getSession(), self::FIREWALL);
        }

        return self::loginRequired();
    }

    /**
     * The answer to a fetched request that needs a new login of the page.
     */
    public static function loginRequired(): Response
    {
        return new Response(null, Response::HTTP_UNAUTHORIZED, [self::MARKER => '1', 'Cache-Control' => 'no-store']);
    }
}
