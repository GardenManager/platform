<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\OpenApi;

use GardenManager\Platform\Api\Exception\ProblemException;

/**
 * What a ProblemSource derives the problems of an API Platform operation from.
 */
final readonly class ApiOperation
{
    /**
     * @param string                                   $route      the name of its route
     * @param list<class-string>                       $handlers   its state provider and processor
     * @param class-string|null                        $input      the class its body is read into, null without a body
     * @param list<string>                             $parameters the names of its query and header parameters
     * @param bool                                     $validated  whether one of the parameters has a constraint
     * @param list<class-string<ProblemException>|int> $problems   the problems it declares itself
     */
    public function __construct(
        public string $route,
        public string $method,
        public string $path,
        public array $handlers = [],
        public ?string $input = null,
        public array $parameters = [],
        public bool $validated = false,
        public array $problems = [],
    ) {}
}
