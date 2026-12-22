<?php

declare(strict_types=1);

namespace GardenManager\Garden;

final class Journal
{
    /** @var list<string> */
    public array $lines = [];

    /**
     * @param list<string> $lines
     */
    public function write(array $lines): void
    {
        $this->lines = [...$this->lines, ...$lines];
    }
}
