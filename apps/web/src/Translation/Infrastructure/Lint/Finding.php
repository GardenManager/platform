<?php

declare(strict_types=1);

namespace GardenManager\Web\Translation\Infrastructure\Lint;

/**
 * A breach of the translation conventions in a file of the project, at a line when one is known.
 */
final readonly class Finding implements \Stringable
{
    /**
     * @param string $file the path relative to the project directory
     */
    public function __construct(
        public string $file,
        public ?int $line,
        public string $message,
    ) {}

    public function __toString(): string
    {
        return null === $this->line
            ? sprintf('%s: %s', $this->file, $this->message)
            : sprintf('%s:%d: %s', $this->file, $this->line, $this->message);
    }
}
