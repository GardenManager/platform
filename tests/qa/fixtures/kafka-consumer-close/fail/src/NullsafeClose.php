<?php

declare(strict_types=1);

namespace Fixture\Demo;

use RdKafka\KafkaConsumer;

final class NullsafeClose
{
    public function __construct(private readonly ?KafkaConsumer $consumer) {}

    public function close(): void
    {
        $this->consumer?->close();
    }
}
