<?php

declare(strict_types=1);

namespace GardenManager\Web\Translation\Infrastructure\Lint;

/**
 * A literal translation key in a template, with the domain Twig gives it.
 */
final readonly class KeyUse
{
    public function __construct(
        public string $domain,
        public string $key,
        public string $file,
        public int $line,
    ) {}
}
