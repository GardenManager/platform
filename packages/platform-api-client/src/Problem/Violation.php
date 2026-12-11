<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Problem;

/**
 * One violation of a validation-failed problem, as the service APIs report it.
 */
final readonly class Violation
{
    public function __construct(
        public string $propertyPath,
        public string $message,
        public ?string $code = null,
    ) {}
}
