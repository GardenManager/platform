<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\OpenTelemetry;

use Closure;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use Throwable;

/**
 * @template-covariant CONTENT_TYPE of string
 *
 * @implements TransportInterface<CONTENT_TYPE>
 */
final readonly class WatchedTransport implements TransportInterface
{
    /**
     * @param TransportInterface<CONTENT_TYPE> $transport
     * @param Closure(): void                  $failed
     */
    public function __construct(
        private TransportInterface $transport,
        private Closure $failed,
    ) {}

    public function contentType(): string
    {
        return $this->transport->contentType();
    }

    /**
     * @return FutureInterface<string|null>
     */
    public function send(string $payload, ?CancellationInterface $cancellation = null): FutureInterface
    {
        return $this->transport->send($payload, $cancellation)->catch(function (Throwable $failure): never {
            ($this->failed)();

            throw $failure;
        });
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->transport->shutdown($cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->transport->forceFlush($cancellation);
    }
}
