<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

/**
 * A Kafka record as the consumer received it. The generation tells whether its partition stayed with the consumer
 * since: a rebalance revokes the records of the earlier generations.
 */
final readonly class Record
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $topic,
        public int $partition,
        public int $offset,
        public ?string $key,
        public ?string $value,
        public array $headers = [],
        public int $generation = 0,
    ) {}

    public function header(string $name): ?string
    {
        return $this->headers[$name] ?? null;
    }

    /**
     * The topic, partition and offset, for logs.
     */
    public function position(): string
    {
        return sprintf('%s/%d@%d', $this->topic, $this->partition, $this->offset);
    }
}
