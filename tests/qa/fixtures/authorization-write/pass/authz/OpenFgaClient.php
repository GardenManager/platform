<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz;

final class OpenFgaClient
{
    /** @var list<string> */
    private array $tuples = [];

    public function check(string $tuple): bool
    {
        return in_array($tuple, $this->tuples, true);
    }

    /**
     * @param list<string> $writes
     */
    public function write(array $writes): void
    {
        $this->tuples = [...$this->tuples, ...$writes];
    }
}
