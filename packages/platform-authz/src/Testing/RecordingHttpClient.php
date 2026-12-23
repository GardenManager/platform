<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Testing;

use Closure;
use GardenManager\PHPStan\WorkerState;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Records the method, URL and JSON body of every request before it sends it through the client it decorates, such as
 * the client of the checker in a kernel test: `requests` holds them across the requests of the kernel. `before` runs with
 * each request before it is sent, for a test of what happens meanwhile.
 */
#[WorkerState(reason: 'A test reads the calls of every request of its kernel.')]
final class RecordingHttpClient implements HttpClientInterface
{
    /** @var list<array{method: string, url: string, json: mixed}> */
    public array $requests = [];

    /** @var (Closure(string, mixed): void)|null with the URL and the JSON body */
    public ?Closure $before = null;

    public function __construct(
        private HttpClientInterface $client,
    ) {}

    /**
     * @param array<array-key, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'json' => $options['json'] ?? null];
        if (null !== $this->before) {
            ($this->before)($url, $options['json'] ?? null);
        }

        return $this->client->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client->stream($responses, $timeout);
    }

    /**
     * @param array<array-key, mixed> $options
     */
    public function withOptions(array $options): static
    {
        $clone = clone $this;
        $clone->client = $this->client->withOptions($options);

        return $clone;
    }
}
