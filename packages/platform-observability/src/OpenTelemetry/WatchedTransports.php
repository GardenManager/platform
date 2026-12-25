<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\OpenTelemetry;

use Closure;
use OpenTelemetry\SDK\Common\Export\TransportFactoryInterface;
use OpenTelemetry\SDK\Common\Export\TransportInterface;

/**
 * Tells of every export that a transport of the factory could not deliver.
 */
final readonly class WatchedTransports implements TransportFactoryInterface
{
    /**
     * @param Closure(): void $failed
     */
    public function __construct(
        private TransportFactoryInterface $factory,
        private Closure $failed,
    ) {}

    /**
     * @template CONTENT_TYPE of string
     *
     * @param CONTENT_TYPE                   $contentType
     * @param array<string, string|string[]> $headers
     * @param string|string[]|null           $compression
     *
     * @return TransportInterface<CONTENT_TYPE>
     */
    public function create(
        string $endpoint,
        string $contentType,
        array $headers = [],
        $compression = null,
        float $timeout = 10.,
        int $retryDelay = 100,
        int $maxRetries = 3,
        ?string $cacert = null,
        ?string $cert = null,
        ?string $key = null,
    ): TransportInterface {
        return new WatchedTransport(
            $this->factory->create($endpoint, $contentType, $headers, $compression, $timeout, $retryDelay, $maxRetries, $cacert, $cert, $key),
            $this->failed,
        );
    }
}
