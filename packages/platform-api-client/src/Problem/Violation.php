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

    /**
     * The Symfony Validator constraint of the code, or null for any other code.
     */
    public function constraintCode(): ?ConstraintCode
    {
        return null === $this->code ? null : ConstraintCode::tryFrom($this->code);
    }
}
