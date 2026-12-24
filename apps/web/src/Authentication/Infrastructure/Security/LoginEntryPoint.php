<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Web\Shell\Application\Query\TurboRequest;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;
use Throwable;

/**
 * Where a request without a login goes. A request that Turbo or a Live Component fetches is a 401 with the header
 * Login-Required, which the Stimulus controller session-expiry turns into a login of the whole page. The firewall does
 * not keep its URL to return to, and keeps the one of a login that is under way in the same session. Any other request
 * starts the login at the provider.
 */
final readonly class LoginEntryPoint implements AuthenticationEntryPointInterface
{
    use TargetPathTrait;

    public const string MARKER = 'Login-Required';
    public const string FIREWALL = 'main';
    /** Before the firewall (1), which replaces the page to return to before it asks for the entry point. */
    public const int PRIORITY = 2;

    /** The attribute of a fetched request that holds the page to return to of a login under way. */
    private const string TARGET_PATH = '_authentication.target_path';

    public function __construct(
        #[Autowire(service: 'security.authenticator.oidc_login.' . self::FIREWALL)]
        private AuthenticationEntryPointInterface $login,
    ) {}

    #[AsEventListener(priority: self::PRIORITY)]
    public function rememberTargetPath(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if ($event->isMainRequest() && self::asksForLogin($event->getThrowable()) && TurboRequest::isFetched($request) && $request->hasPreviousSession()) {
            $request->attributes->set(self::TARGET_PATH, $this->getTargetPath($request->getSession(), self::FIREWALL));
        }
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        if (!TurboRequest::isFetched($request)) {
            return $this->login->start($request, $authException);
        }
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $target = $request->attributes->get(self::TARGET_PATH);
            if (is_string($target)) {
                $this->saveTargetPath($request->getSession(), self::FIREWALL, $target);
            } else {
                $this->removeTargetPath($request->getSession(), self::FIREWALL);
            }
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

    /**
     * Whether the firewall may ask for the entry point. Any other failure may be that of the session store itself.
     */
    private static function asksForLogin(Throwable $exception): bool
    {
        for ($current = $exception; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof AuthenticationException || $current instanceof AccessDeniedException) {
                return true;
            }
        }

        return false;
    }
}
