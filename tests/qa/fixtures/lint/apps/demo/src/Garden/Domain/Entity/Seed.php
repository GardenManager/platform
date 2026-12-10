<?php
namespace Fixture\Demo\Garden\Domain\Entity;

final readonly class Seed {
    public function __construct(public string $variety) {}
    public function variety() : string
    {
        return $this->variety;
    }
}
