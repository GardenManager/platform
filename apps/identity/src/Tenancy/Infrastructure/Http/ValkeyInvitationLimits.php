<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http;

use GardenManager\Identity\Tenancy\Application\InvitationLimits;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * Counts in Valkey. An email over a limit is a 429 with Retry-After, and one that cannot be counted a 503.
 */
final readonly class ValkeyInvitationLimits implements InvitationLimits
{
    public function __construct(
        private RateLimiterFactoryInterface $senderLimiter,
        private RateLimiterFactoryInterface $tenantLimiter,
        private ClockInterface $clock,
    ) {}

    /**
     * An email that one of the limits refuses counts for neither, unless a concurrent one took the last place meanwhile.
     */
    public function countEmail(Uuid $senderId, Ulid $tenantId): void
    {
        try {
            $limiters = [$this->senderLimiter->create($senderId->toRfc4122()), $this->tenantLimiter->create($tenantId->toBase32())];
            $exceeded = array_filter(array_map(static fn(LimiterInterface $limiter): RateLimit => $limiter->consume(0), $limiters), static fn(RateLimit $limit): bool => $limit->getRemainingTokens() < 1);
            if ([] === $exceeded) {
                $exceeded = array_filter(array_map(static fn(LimiterInterface $limiter): RateLimit => $limiter->consume(), $limiters), static fn(RateLimit $limit): bool => !$limit->isAccepted());
            }
        } catch (Throwable $failure) {
            throw new ServiceUnavailableHttpException(null, 'The invitation limits are unavailable.', $failure);
        }
        if ([] !== $exceeded) {
            $retryAt = max(array_map(static fn(RateLimit $limit): int => $limit->getRetryAfter()->getTimestamp(), $exceeded));

            throw new TooManyRequestsHttpException(max(1, $retryAt - $this->clock->now()->getTimestamp()), 'The user or the tenant sent too many invitations.');
        }
    }
}
