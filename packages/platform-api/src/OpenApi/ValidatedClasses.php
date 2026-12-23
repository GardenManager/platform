<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\OpenApi;

use Symfony\Component\Validator\Mapping\ClassMetadataInterface;
use Symfony\Component\Validator\Mapping\Factory\MetadataFactoryInterface;

/**
 * Tells whether a class has a validation constraint.
 */
final readonly class ValidatedClasses
{
    public function __construct(
        private ?MetadataFactoryInterface $metadata = null,
    ) {}

    /**
     * @param class-string $class
     */
    public function has(string $class): bool
    {
        if (null === $this->metadata || !$this->metadata->hasMetadataFor($class)) {
            return false;
        }
        $metadata = $this->metadata->getMetadataFor($class);

        return [] !== $metadata->getConstraints() || $metadata instanceof ClassMetadataInterface && [] !== $metadata->getConstrainedProperties();
    }
}
