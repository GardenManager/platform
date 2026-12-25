<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Audit;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ProcessorInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reports what every answer with a ReportsRead resource shows, with the declared query parameters of the request,
 * around the processor of API Platform that builds the answer.
 *
 * @implements ProcessorInterface<mixed, mixed>
 */
final readonly class ReadReportProcessor implements ProcessorInterface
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
        $request = $context['request'] ?? null;
        if ($response instanceof Response && $resource instanceof ReportsRead && $request instanceof Request) {
            new ReadReport($resource->readIds(), self::parameters($operation))->reportFor($request);
        }

        return $response;
    }

    /**
     * @return array<string, mixed> the query parameters of the request that the operation declares, by name
     */
    public static function parameters(Operation $operation): array
    {
        $parameters = [];
        foreach ($operation->getParameters() ?? [] as $name => $parameter) {
            $value = $parameter instanceof QueryParameter ? $parameter->getValue() : null;
            if (is_scalar($value) || is_array($value)) {
                $parameters[$name] = $value;
            }
        }

        return $parameters;
    }
}
