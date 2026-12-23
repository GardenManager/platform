<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\OpenApi;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class PlantInput
{
    public function __construct(
        #[Assert\NotBlank]
        public string $name = '',
    ) {}
}
