<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http;

use GardenManager\Identity\Tenancy\Application\InvitationLimits;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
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

    public function countEmail(Uuid $senderId, Ulid $tenantId): void
    {
        // An email over the limit of its sender takes nothing from the tenant.
        $this->count($this->senderLimiter, $senderId->toRfc4122(), 'The user sent too many invitations.');
        $this->count($this->tenantLimiter, $tenantId->toBase32(), 'The tenant sent too many invitations.');
    }

    private function count(RateLimiterFactoryInterface $limiter, string $key, string $exceeded): void
    {
        try {
            $limit = $limiter->create($key)->consume();
        } catch (Throwable $failure) {
            throw new ServiceUnavailableHttpException(null, 'The invitation limits are unavailable.', $failure);
        }
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp()), $exceeded);
        }
    }
}
