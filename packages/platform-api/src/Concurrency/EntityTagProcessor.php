<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Concurrency;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the ETag of every answer with a Versioned resource, around the processor of API Platform that builds it.
 *
 * @implements ProcessorInterface<mixed, mixed>
 */
final readonly class EntityTagProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<mixed, mixed> $decorated
     */
    public function __construct(
        private ProcessorInterface $decorated,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $response = $this->decorated->process($data, $operation, $uriVariables, $context);
        $resource = $context['original_data'] ?? null;
        if ($response instanceof Response && $resource instanceof Versioned) {
            $response->headers->set('ETag', EntityTag::of($resource->version()));
        }

        return $response;
    }
}
