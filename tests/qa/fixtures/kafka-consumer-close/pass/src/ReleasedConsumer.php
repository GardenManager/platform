<?php

declare(strict_types=1);

namespace Fixture\Demo;

use RdKafka\Conf;
use RdKafka\KafkaConsumer;

final class ReleasedConsumer
{
    private ?KafkaConsumer $consumer = null;

    public function open(Conf $conf): void
    {
        $this->consumer = new KafkaConsumer($conf);
    }

    public function isOpen(): bool
    {
        return null !== $this->consumer;
    }

    public function close(Handle $handle): void
    {
        $handle->close();
        $this->consumer = null;
    }
}
