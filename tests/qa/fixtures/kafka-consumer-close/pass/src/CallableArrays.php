<?php

declare(strict_types=1);

namespace Fixture\Demo;

use RdKafka\KafkaConsumer;

final class CallableArrays
{
    /**
     * @return array{array{KafkaConsumer, string}, array{Handle, string}}
     */
    public function callables(KafkaConsumer $consumer, Handle $handle): array
    {
        return [[$consumer, 'getAssignment'], [$handle, 'close']];
    }
}
