<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\OpenApi;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use ArrayObject;
use GardenManager\Platform\Api\Concurrency\ConditionalRequests;
use GardenManager\Platform\Api\Concurrency\Versioned;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Api\Idempotency\KeyedRoutes;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * Documents the headers of the writes from the rules that the requests meet: the Idempotency-Key of every keyed POST
 * with the mark of a replay, the If-Match of every PATCH, and the ETag of every answer with a Versioned resource.
 */
final readonly class WriteHeadersOpenApiFactory implements OpenApiFactoryInterface
{
    public function __construct(
        private OpenApiFactoryInterface $decorated,
        private RouterInterface $router,
        private KeyedRoutes $keyed,
    ) {}

    /**
     * @param array<string, mixed> $context
     */
    public function __invoke(array $context = []): OpenApi
    {
        $document = ($this->decorated)($context);
        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $path = str_replace('.{_format}', '', $route->getPath());
            foreach ($route->getMethods() as $method) {
                $item = $document->getPaths()->getPath($path);
                if (null !== $item) {
                    $document->getPaths()->addPath($path, $this->documented($item, $method, $name, $route));
                }
            }
        }

        return $document;
    }

    private function documented(PathItem $item, string $method, string $name, Route $route): PathItem
    {
        $resource = $route->getDefault('_api_resource_class');
        $versioned = is_string($resource) && is_a($resource, Versioned::class, true);
        $get = $item->getGet();
        $post = $item->getPost();
        $patch = $item->getPatch();

        return match (true) {
            'GET' === $method && null !== $get && $versioned => $item->withGet($this->tagged($get)),
            'PATCH' === $method && null !== $patch => $item->withPatch($this->tagged($patch->withParameter(new Parameter(
                ConditionalRequests::HEADER,
                'header',
                'The ETag that the resource was read with. A request without it is a 428 if-match-missing problem, and one with the ETag of an earlier version a 412 version-stale problem that changes nothing.',
                true,
                schema: ['type' => 'string'],
            )))),
            'POST' === $method && null !== $post => $item->withPost($this->created($post, $this->keyed->needKey($method, $name), $versioned)),
            default => $item,
        };
    }

    private function created(Operation $post, bool $keyed, bool $versioned): Operation
    {
        if ($keyed) {
            $post = self::withResponseHeader($post->withParameter(new Parameter(
                IdempotencyKeys::HEADER,
                'header',
                'A new key of the client for this request, such as a UUID. For 24 hours a repetition with the same key and body gets the first answer again; one with another body is a 422 idempotency-key-reused problem, one whose first request is still running a 409 idempotency-key-in-progress problem, and a request without a key a 400 idempotency-key-missing problem.',
                true,
                schema: ['type' => 'string', 'minLength' => 1, 'maxLength' => IdempotencyKeys::MAX_KEY_LENGTH],
            )), IdempotencyKeys::REPLAYED_HEADER, 'Set when the answer is that of the first request with the key.', ['type' => 'string', 'enum' => ['true']]);
        }

        return $versioned ? $this->tagged($post) : $post;
    }

    private function tagged(Operation $operation): Operation
    {
        return self::withResponseHeader($operation, 'ETag', 'The version of the resource, which the If-Match of a PATCH names.', ['type' => 'string']);
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function withResponseHeader(Operation $operation, string $name, string $description, array $schema): Operation
    {
        foreach ($operation->getResponses() ?? [] as $status => $response) {
            if ($response instanceof Response && str_starts_with((string) $status, '2')) {
                $headers = new ArrayObject($response->getHeaders()?->getArrayCopy() ?? []);
                $headers[$name] = ['description' => $description, 'schema' => $schema];
                $operation = $operation->withResponse($status, $response->withHeaders($headers));
            }
        }

        return $operation;
    }
}
