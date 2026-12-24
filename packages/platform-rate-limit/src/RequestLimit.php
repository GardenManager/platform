<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Throwable;

/**
 * One limiter of requests. The first request of a window over the limit is a warning in the log; the metric counts all.
 * Neither names the address of the client.
 */
final readonly class RequestLimit
{
    public function __construct(
        public string $name,
        public LimitedBy $by,
        public WithoutValkey $withoutValkey,
        private ValkeyWindowFactory $windows,
        private RateLimitMetrics $metrics,
        private LoggerInterface $logger,
        private ?TokenStorageInterface $tokens = null,
    ) {}

    /**
     * Counts the request. One without a principal passes a limiter by principal, since the firewall answers it.
     *
     * @throws RateLimitExceeded|ServiceUnavailableHttpException
     */
    public function count(Request $request): void
    {
        $key = match ($this->by) {
            LimitedBy::Address => ClientAddress::of($request),
            LimitedBy::Principal => $this->tokens?->getToken()?->getUserIdentifier(),
        };
        if (null === $key) {
            return;
        }
        $window = $this->windows->create($key);
        try {
            $count = $window->count();
        } catch (Throwable $failure) {
            $this->uncounted($failure);

            return;
        }
        if (!$count->exceeded()) {
            return;
        }
        $this->metrics->add($this->name, RateLimitMetrics::REFUSED);
        if ($count->exceededNow()) {
            $this->logger->warning('The limit "{limiter}" of {limit} requests is reached; further ones are refused for {seconds} s.', [
                'limiter' => $this->name,
                'limit' => $count->limit,
                'seconds' => $count->secondsLeft,
            ]);
        }

        throw new RateLimitExceeded($this->name, $count->secondsLeft);
    }

    private function uncounted(Throwable $failure): void
    {
        $this->metrics->add($this->name, RateLimitMetrics::UNCOUNTED);
        if (WithoutValkey::Refuse === $this->withoutValkey) {
            throw new ServiceUnavailableHttpException(null, sprintf('The limit "%s" is unavailable.', $this->name), $failure);
        }
        $this->logger->warning('Valkey does not count the limit "{limiter}", so the request passes without it: {message}', [
            'limiter' => $this->name,
            'message' => $failure->getMessage(),
        ]);
    }
}
