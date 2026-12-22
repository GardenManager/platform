<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz;

final class TupleStore
{
    /** @var list<string> */
    private array $tuples = [];

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return $this->tuples;
    }

    /**
     * @param list<string> $writes
     */
    public function write(array $writes): void
    {
        $this->tuples = [...$this->tuples, ...$writes];
    }
}
