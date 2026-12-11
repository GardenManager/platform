<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Http;

use GardenManager\Platform\Observability\Trace\TraceContext;
use GardenManager\Platform\Observability\Trace\TraceParent;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Sends the trace context with every request: a traceparent header that is a child of the current context, with a
 * parent id of its own per request, and the tracestate when there is one.
 */
final class TraceContextHttpClient implements HttpClientInterface, ResetInterface
{
    use DecoratorTrait;

    public function __construct(
        HttpClientInterface $client,
        private readonly TraceContext $context,
    ) {
        $this->client = $client;
    }

    /**
     * @param array<mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $headers = $options['headers'] ?? [];
        $headers = is_array($headers) ? $headers : [];
        $headers[TraceParent::HEADER] = $this->context->traceParent()->child()->toHeader();
        $state = $this->context->traceState();
        if (null !== $state) {
            $headers[TraceContext::STATE_HEADER] = $state;
        }
        $options['headers'] = $headers;

        return $this->client->request($method, $url, $options);
    }
}
