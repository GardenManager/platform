<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\OpenApi;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use GardenManager\Platform\Api\Exception\ProblemException;
use LogicException;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * The API Platform operations of the service by route name.
 */
final readonly class ApiOperations
{
    /**
     * The extra property in which an operation lists the problems of its module: the classes of ProblemException, and
     * the status of a problem without a class, such as 429.
     */
    public const string PROBLEMS = 'problems';

    public function __construct(
        private RouterInterface $router,
        private ResourceMetadataCollectionFactoryInterface $resources,
    ) {}

    /**
     * @return array<string, ApiOperation> by route name
     */
    public function all(): array
    {
        $operations = [];
        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $operation = $this->operation($name, $route);
            if (null !== $operation) {
                $operations[$name] = $operation;
            }
        }

        return $operations;
    }

    public function of(string $route): ?ApiOperation
    {
        $declaration = $this->router->getRouteCollection()->get($route);

        return null === $declaration ? null : $this->operation($route, $declaration);
    }

    private function operation(string $name, Route $route): ?ApiOperation
    {
        $resource = $route->getDefault('_api_resource_class');
        $operationName = $route->getDefault('_api_operation_name');
        if (!is_string($resource)) {
            return null;
        }
        $operation = $this->resources->create($resource)->getOperation(is_string($operationName) ? $operationName : $name);
        if (!$operation instanceof HttpOperation) {
            return null;
        }
        self::assertDocumentsNoProblem($name, $operation->getOpenapi());
        $parameters = [];
        $validated = false;
        foreach ($operation->getParameters() ?? [] as $key => $parameter) {
            $parameters[] = $key;
            $validated = $validated || !in_array($parameter->getConstraints(), [null, []], true);
        }

        return new ApiOperation(
            $name,
            $operation->getMethod(),
            str_replace('.{_format}', '', $route->getPath()),
            array_values(array_filter([$operation->getProvider(), $operation->getProcessor()], static fn(mixed $handler): bool => is_string($handler) && class_exists($handler))),
            self::input($operation, $resource),
            $parameters,
            $validated,
            self::problems($name, $operation->getExtraProperties()[self::PROBLEMS] ?? []),
        );
    }

    /**
     * A problem that an operation documents by hand could differ from the ones it answers.
     */
    private static function assertDocumentsNoProblem(string $route, mixed $documentation): void
    {
        foreach (array_keys($documentation instanceof OpenApiOperation ? $documentation->getResponses() ?? [] : []) as $status) {
            if (!str_starts_with((string) $status, '2')) {
                throw new LogicException(sprintf('The operation "%s" documents the response %s itself; list its problems in the extra property "%s".', $route, $status, self::PROBLEMS));
            }
        }
    }

    /**
     * @return class-string|null
     */
    private static function input(HttpOperation $operation, string $resource): ?string
    {
        if (!in_array($operation->getMethod(), ['POST', 'PUT', 'PATCH'], true) || false === $operation->canDeserialize()) {
            return null;
        }
        $input = $operation->getInput();
        $class = is_array($input) && array_key_exists('class', $input) ? $input['class'] : $resource;

        return false !== $input && is_string($class) && class_exists($class) ? $class : null;
    }

    /**
     * @return list<class-string<ProblemException>|int>
     */
    private static function problems(string $route, mixed $declared): array
    {
        $problems = [];
        foreach (is_array($declared) ? $declared : [$declared] as $problem) {
            if (!is_int($problem) && !(is_string($problem) && is_subclass_of($problem, ProblemException::class))) {
                throw new LogicException(sprintf('The operation "%s" declares the problem %s; a problem is a class of %s or a status.', $route, var_export($problem, true), ProblemException::class));
            }
            $problems[] = $problem;
        }

        return $problems;
    }
}
