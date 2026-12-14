<?php

declare(strict_types=1);

namespace Fixture\Worker;

final class ConstructorOnly
{
    private string $name;

    public function __construct(string $name, private readonly string $prefix)
    {
        $this->name = $name;
    }

    public function name(): string
    {
        return $this->prefix . $this->name;
    }
}
