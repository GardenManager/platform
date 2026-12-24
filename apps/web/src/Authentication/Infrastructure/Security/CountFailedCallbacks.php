<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Platform\RateLimit\RateLimitExceeded;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/**
 * Counts and logs each callback of the provider that ended without a login, once, with a LoginFailureReason and nothing
 * of the request or the provider. A callback over its rate limit is not counted, since rate_limit.requests has it.
 *
 * oidc_login takes a login out of the session as soon as the state of the callback names it, whatever comes next, so a
 * session that lost no attribute tells an unknown state.
 */
final readonly class CountFailedCallbacks
{
    /** After the rate limit of the callback (10) and before the firewall (8). */
    public const int BEFORE_FIREWALL = 9;
    /** Before RestartLoginOnRefusedToken (16) and the error handling. */
    public const int BEFORE_ERROR_HANDLING = 32;

    private const string ROUTE = '_oidc_login_callback_' . LoginEntryPoint::FIREWALL;
    /** The request attribute with the names of the session attributes before the firewall. */
    private const string SESSION_BEFORE = '_authentication.session_before';
    /** The request attribute of a callback that was counted. */
    private const string COUNTED = '_authentication.failure_counted';

    public function __construct(
        private LoginMetrics $metrics,
        private LoggerInterface $logger,
    ) {}

    #[AsEventListener(priority: self::BEFORE_FIREWALL)]
    public function rememberSession(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if ($event->isMainRequest() && self::isCallback($request) && $request->hasPreviousSession()) {
            $request->attributes->set(self::SESSION_BEFORE, self::sessionAttributes($request));
        }
    }

    #[AsEventListener]
    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $request = $event->getRequest();
        $this->count($request, match (true) {
            MarkCodeExchange::hasBegun($request) => LoginFailureReason::CodeExchange,
            self::hasTakenLogin($request) => LoginFailureReason::ProviderError,
            default => LoginFailureReason::UnknownState,
        });
    }

    #[AsEventListener(priority: self::BEFORE_ERROR_HANDLING)]
    public function onException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        $exception = $event->getThrowable();
        if (!$event->isMainRequest() || !self::isCallback($request) || $exception instanceof RateLimitExceeded) {
            return;
        }
        $this->count($request, match (true) {
            $exception instanceof LoginHookFailed => LoginFailureReason::LoginHook,
            // A parameter that is no text, which oidc_login refuses before it looks at the state.
            $exception instanceof BadRequestHttpException => LoginFailureReason::UnknownState,
            default => LoginFailureReason::InternalError,
        });
    }

    private function count(Request $request, LoginFailureReason $reason): void
    {
        if ($request->attributes->getBoolean(self::COUNTED)) {
            return;
        }
        $request->attributes->set(self::COUNTED, true);
        $this->metrics->failed($reason);
        $this->logger->warning('A callback of the provider ended without a login: {reason}', ['reason' => $reason->value]);
    }

    private static function hasTakenLogin(Request $request): bool
    {
        $before = $request->attributes->get(self::SESSION_BEFORE);

        return is_array($before) && [] !== array_diff(array_filter($before, is_string(...)), self::sessionAttributes($request));
    }

    /**
     * @return list<string>
     */
    private static function sessionAttributes(Request $request): array
    {
        return array_map(strval(...), array_keys($request->getSession()->all()));
    }

    /**
     * Whether the browser returns from the provider with this request.
     */
    public static function isCallback(Request $request): bool
    {
        return self::ROUTE === $request->attributes->get('_route');
    }
}
