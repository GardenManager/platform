<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * A span of a trace as the Jaeger query API answers it.
 */
final readonly class Span
{
    /**
     * @param array<string, string> $tags the attributes, the span kind among them, as text
     */
    public function __construct(
        public string $traceId,
        public string $id,
        public ?string $parentId,
        public string $service,
        public string $name,
        public array $tags,
    ) {}

    /**
     * server, client, producer, consumer or internal.
     */
    public function kind(): string
    {
        return $this->tags['span.kind'] ?? 'internal';
    }

    public function tag(string $key): ?string
    {
        return $this->tags[$key] ?? null;
    }

    public function describe(): string
    {
        return sprintf('%s %s span %s "%s"', $this->service, $this->kind(), $this->id, $this->name);
    }
}
