<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http;

use GardenManager\Identity\Tenancy\Application\InvitationLimits;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationLimitReached;
use GardenManager\Platform\RateLimit\RateLimitMetrics;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * Counts in Valkey. An email over a limit is an InvitationLimitReached, and one that cannot be counted a 503.
 */
final readonly class ValkeyInvitationLimits implements InvitationLimits
{
    public function __construct(
        private RateLimiterFactoryInterface $senderLimiter,
        private RateLimiterFactoryInterface $tenantLimiter,
        private ClockInterface $clock,
        private RateLimitMetrics $metrics,
    ) {}

    /**
     * An email that one of the limits refuses counts for neither, unless a concurrent one took the last place meanwhile.
     */
    public function countEmail(Uuid $senderId, Ulid $tenantId): void
    {
        try {
            $limiters = ['invitation-sender' => $this->senderLimiter->create($senderId->toRfc4122()), 'invitation-tenant' => $this->tenantLimiter->create($tenantId->toBase32())];
            $exceeded = array_filter(array_map(static fn(LimiterInterface $limiter): RateLimit => $limiter->consume(0), $limiters), static fn(RateLimit $limit): bool => $limit->getRemainingTokens() < 1);
            if ([] === $exceeded) {
                $exceeded = array_filter(array_map(static fn(LimiterInterface $limiter): RateLimit => $limiter->consume(), $limiters), static fn(RateLimit $limit): bool => !$limit->isAccepted());
            }
        } catch (Throwable $failure) {
            $this->metrics->add('invitation-email', RateLimitMetrics::UNCOUNTED);

            throw new ServiceUnavailableHttpException(null, 'The invitation limits are unavailable.', $failure);
        }
        if ([] !== $exceeded) {
            foreach (array_keys($exceeded) as $limiter) {
                $this->metrics->add($limiter, RateLimitMetrics::REFUSED);
            }
            $retryAt = max(array_map(static fn(RateLimit $limit): int => $limit->getRetryAfter()->getTimestamp(), $exceeded));

            throw InvitationLimitReached::until($retryAt - $this->clock->now()->getTimestamp());
        }
    }
}
