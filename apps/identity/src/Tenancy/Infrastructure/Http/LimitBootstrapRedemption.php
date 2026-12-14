<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Throwable;

#[AsEventListener(priority: 7)]
final readonly class LimitBootstrapRedemption
{
    public function __construct(
        private CurrentPrincipal $principal,
        private RateLimiterFactoryInterface $bootstrapLimiter,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || 'redeem_bootstrap_token' !== $event->getRequest()->attributes->get('_route')) {
            return;
        }

        $principal = $this->principal->get();
        try {
            $limit = $this->bootstrapLimiter->create($principal->id)->consume();
        } catch (Throwable $failure) {
            throw new ServiceUnavailableHttpException(null, 'Bootstrap rate limiting is unavailable.', $failure);
        }

        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }
    }
}
