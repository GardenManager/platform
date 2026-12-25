<?php

declare(strict_types=1);

namespace GardenManager\Garden\Tests;

use Temporal\Activity\ActivityInterface;

#[ActivityInterface('hello.')]
final readonly class HelloSteps
{
    public function greet(string $name): string
    {
        return $name;
    }
}
