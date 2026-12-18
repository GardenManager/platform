<?php

declare(strict_types=1);

namespace Fixture\Demo;

use RdKafka\KafkaConsumer;

final class CallableArrayClose
{
    public function observe(KafkaConsumer $consumer): void
    {
        register_shutdown_function([$consumer, 'close']);
    }
}
