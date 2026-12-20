<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz;

use GardenManager\Platform\Authz\Exception\OpenFgaException;
use InvalidArgumentException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Keeps the answers of Check in a cache pool for a few seconds, keyed by the store, the model and the tuple. A check
 * of higher consistency always asks OpenFGA and replaces the cached answer; a failure is never cached.
 */
final readonly class CheckCache
{
    public const int MAX_TTL = 10;

    /**
     * @param int $ttl in seconds, at most MAX_TTL
     */
    public function __construct(
        private OpenFgaClient $client,
        private CacheInterface $cache,
        private int $ttl,
    ) {
        if ($ttl < 1 || $ttl > self::MAX_TTL) {
            throw new InvalidArgumentException(sprintf('The TTL %d s of the check cache is not between 1 and %d s.', $ttl, self::MAX_TTL));
        }
    }

    /**
     * @throws OpenFgaException
     */
    public function check(TupleKey $tuple, Consistency $consistency = Consistency::MinimizeLatency): bool
    {
        $settings = $this->client->settings;
        $key = 'openfga.check.' . hash('xxh128', implode("\n", [$settings->storeId, $settings->modelId, $tuple->user, $tuple->relation, $tuple->object]));

        return $this->cache->get($key, function (ItemInterface $item) use ($tuple, $consistency): bool {
            $item->expiresAfter($this->ttl);

            return $this->client->check($tuple, $consistency);
        }, Consistency::HigherConsistency === $consistency ? INF : null);
    }
}
