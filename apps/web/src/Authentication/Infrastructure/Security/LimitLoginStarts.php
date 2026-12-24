<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Platform\RateLimit\PlatformRateLimitBundle;
use GardenManager\Platform\RateLimit\RateLimitExceeded;
use GardenManager\Platform\RateLimit\RequestLimit;
use GardenManager\Web\Shell\Application\Query\TurboRequest;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Counts a request without a login that would start one at the provider, whatever page it asks for, before the firewall
 * keeps that page and the state of the login in a new session. The routes of the login are counted before the firewall.
 */
#[AsEventListener(priority: self::PRIORITY)]
final readonly class LimitLoginStarts
{
    public const int PRIORITY = LoginEntryPoint::PRIORITY + 1;

    public function __construct(
        #[Autowire(service: PlatformRateLimitBundle::LIMIT_PREFIX . 'login-start')]
        private RequestLimit $limit,
        private TokenStorageInterface $tokens,
    ) {}

    public function __invoke(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || null !== $this->tokens->getToken() || TurboRequest::isFetched($request) || !LoginEntryPoint::asksForLogin($event->getThrowable())) {
            return;
        }
        try {
            $this->limit->count($request);
        } catch (RateLimitExceeded $exceeded) {
            $event->setThrowable($exceeded);
        }
    }
}
