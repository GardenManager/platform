<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\OpenApi;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Reference;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use ArrayObject;
use GardenManager\Platform\Api\Http\Problem;
use LogicException;

/**
 * Documents the problems of every operation: one schema per problem type, one response per status, a oneOf by type
 * where a status has several, and the default response for any other failure. A status with one problem refers to a
 * shared response. The error responses of API Platform go.
 */
final readonly class ProblemResponsesOpenApiFactory implements OpenApiFactoryInterface
{
    /** The schema of any problem. */
    public const string PROBLEM = 'Problem';

    /** The default response of every operation. */
    public const string UNEXPECTED = 'UnexpectedProblem';

    public function __construct(
        private OpenApiFactoryInterface $decorated,
        private ApiOperations $operations,
        private OperationProblems $problems,
    ) {}

    /**
     * @param array<string, mixed> $context
     */
    public function __invoke(array $context = []): OpenApi
    {
        $document = ($this->decorated)($context);
        /** @var array<string, array<string, mixed>> $schemas */
        $schemas = [self::PROBLEM => [
            'type' => 'object',
            'description' => 'An RFC 9457 problem.',
            'properties' => [
                'type' => ['type' => 'string', 'description' => 'The stable slug of the problem type.'],
                'title' => ['type' => 'string'],
                'status' => ['type' => 'integer', 'minimum' => 400, 'maximum' => 599],
                'detail' => ['type' => 'string'],
            ],
            'required' => ['type', 'title', 'status'],
        ]];
        $responses = [self::UNEXPECTED => new Response(
            'Any other failure, such as an internal-server-error with the status 500.',
            self::content(self::schemaReference(self::PROBLEM)),
        )];
        $replaced = [];
        foreach ($this->operations->all() as $operation) {
            $path = $document->getPaths()->getPath($operation->path);
            $documented = null === $path ? null : self::operation($path, $operation->method);
            if (null === $path || null === $documented) {
                continue;
            }
            $byStatus = [];
            foreach ($this->problems->of($operation) as $problem) {
                $schemas[$problem->name()] = $problem->schema();
                $byStatus[$problem->status][] = $problem;
            }
            $answers = array_filter($documented->getResponses() ?? [], static fn(int|string $status): bool => str_starts_with((string) $status, '2'), ARRAY_FILTER_USE_KEY);
            $replaced = [...$replaced, ...self::schemasOf(array_diff_key($documented->getResponses() ?? [], $answers))];
            foreach ($byStatus as $status => $problems) {
                if (1 === count($problems)) {
                    $responses[$problems[0]->name()] = self::response($problems);
                    $answers[$status] = self::responseReference($problems[0]->name());
                } else {
                    $answers[$status] = self::response($problems);
                }
            }
            $answers['default'] = self::responseReference(self::UNEXPECTED);
            $document->getPaths()->addPath($operation->path, self::withOperation($path, $operation->method, $documented->withResponses($answers)));
        }
        ksort($schemas);
        ksort($responses);
        $components = $document->getComponents();

        return $document->withComponents($components
            ->withSchemas(new ArrayObject([...array_diff_key($components->getSchemas()?->getArrayCopy() ?? [], array_flip($replaced)), ...$schemas]))
            ->withResponses(new ArrayObject([...$components->getResponses()?->getArrayCopy() ?? [], ...$responses])));
    }

    private static function operation(PathItem $path, string $method): ?Operation
    {
        return match ($method) {
            'GET' => $path->getGet(),
            'POST' => $path->getPost(),
            'PUT' => $path->getPut(),
            'PATCH' => $path->getPatch(),
            'DELETE' => $path->getDelete(),
            default => throw new LogicException(sprintf('No problems are documented for the method %s.', $method)),
        };
    }

    private static function withOperation(PathItem $path, string $method, Operation $operation): PathItem
    {
        return match ($method) {
            'GET' => $path->withGet($operation),
            'POST' => $path->withPost($operation),
            'PUT' => $path->withPut($operation),
            'PATCH' => $path->withPatch($operation),
            default => $path->withDelete($operation),
        };
    }

    /**
     * The names of the schemas that API Platform documents its own errors with, which no problem has.
     *
     * @param array<array-key, mixed> $responses
     *
     * @return list<string>
     */
    private static function schemasOf(array $responses): array
    {
        $names = [];
        foreach ($responses as $response) {
            foreach ($response instanceof Response ? $response->getContent() ?? [] : [] as $media) {
                $reference = $media instanceof MediaType ? $media->getSchema()['$ref'] ?? null : null;
                if (is_string($reference)) {
                    $names[] = basename($reference);
                }
            }
        }

        return $names;
    }

    /**
     * @param non-empty-list<DeclaredProblem> $problems of one status
     */
    private static function response(array $problems): Response
    {
        $headers = [];
        $references = [];
        $mapping = [];
        foreach ($problems as $problem) {
            $headers += $problem->headers;
            $references[] = self::schemaReference($problem->name());
            $mapping[$problem->type] = '#/components/schemas/' . $problem->name();
        }

        return new Response(
            implode(', or ', array_map(static fn(DeclaredProblem $problem): string => $problem->title, $problems)) . '.',
            self::content(1 === count($references) ? $references[0] : [
                'oneOf' => $references,
                'discriminator' => ['propertyName' => 'type', 'mapping' => $mapping],
            ]),
            [] === $headers ? null : new ArrayObject($headers),
        );
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return ArrayObject<string, mixed>
     */
    private static function content(array $schema): ArrayObject
    {
        /** @var ArrayObject<string, mixed> $content */
        $content = new ArrayObject([Problem::CONTENT_TYPE => ['schema' => $schema]]);

        return $content;
    }

    /**
     * @return array{'$ref': string}
     */
    private static function schemaReference(string $name): array
    {
        return ['$ref' => '#/components/schemas/' . $name];
    }

    private static function responseReference(string $name): Reference
    {
        return new Reference('#/components/responses/' . $name);
    }
}
