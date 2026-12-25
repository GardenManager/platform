<?php

declare(strict_types=1);

namespace Temporal\Client;

final readonly class WorkflowClient
{
    public static function create(string $address): self
    {
        return new self($address);
    }

    public function __construct(public string $address) {}

    public function start(string $workflow): string
    {
        return $this->address . $workflow;
    }
}
