<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * A trace as the Jaeger query API answers it, with the JSON of the answer.
 */
final readonly class Trace
{
    /**
     * @param list<Span> $spans
     */
    private function __construct(
        public string $id,
        public array $spans,
        public string $json,
    ) {}

    /**
     * The trace of the answer of GET /api/traces/{id}.
     */
    public static function fromJaeger(string $id, string $json): self
    {
        $answer = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $trace = is_array($answer) && is_array($answer['data'] ?? null) ? $answer['data'][0] ?? null : null;
        if (!is_array($trace) || !is_array($trace['spans'] ?? null) || !is_array($trace['processes'] ?? null)) {
            throw new \UnexpectedValueException(sprintf('The answer of GET /api/traces/%s holds no trace: %s', $id, $json));
        }
        $services = [];
        foreach ($trace['processes'] as $key => $process) {
            $services[$key] = is_array($process) && is_string($process['serviceName'] ?? null) ? $process['serviceName'] : '';
        }
        $spans = [];
        foreach ($trace['spans'] as $span) {
            if (!is_array($span)) {
                continue;
            }
            $parents = array_filter(
                is_array($span['references'] ?? null) ? $span['references'] : [],
                static fn(mixed $reference): bool => is_array($reference) && 'CHILD_OF' === ($reference['refType'] ?? null),
            );
            $parent = array_first($parents);
            $tags = [];
            foreach (is_array($span['tags'] ?? null) ? $span['tags'] : [] as $tag) {
                if (is_array($tag) && is_string($tag['key'] ?? null) && is_scalar($tag['value'] ?? null)) {
                    $tags[$tag['key']] = (string) $tag['value'];
                }
            }
            $spans[] = new Span(
                self::text($span['traceID'] ?? null),
                self::text($span['spanID'] ?? null),
                is_array($parent) && is_string($parent['spanID'] ?? null) ? $parent['spanID'] : null,
                $services[self::text($span['processID'] ?? null)] ?? '',
                self::text($span['operationName'] ?? null),
                $tags,
            );
        }

        return new self($id, $spans, $json);
    }

    /**
     * The spans of $service of $kind, named $name if given.
     *
     * @return list<Span>
     */
    public function spans(string $service, string $kind, ?string $name = null): array
    {
        return array_values(array_filter(
            $this->spans,
            static fn(Span $span): bool => $service === $span->service && $kind === $span->kind() && (null === $name || $name === $span->name),
        ));
    }

    public function span(string $id): ?Span
    {
        return array_find($this->spans, static fn(Span $span): bool => $id === $span->id);
    }

    /**
     * Whether $ancestor is the parent of $span, or the parent of one of its ancestors.
     */
    public function isBelow(Span $span, Span $ancestor): bool
    {
        $seen = [];
        for ($parent = $span->parentId; null !== $parent && !isset($seen[$parent]); $parent = $this->span($parent)?->parentId) {
            if ($parent === $ancestor->id) {
                return true;
            }
            $seen[$parent] = true;
        }

        return false;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
