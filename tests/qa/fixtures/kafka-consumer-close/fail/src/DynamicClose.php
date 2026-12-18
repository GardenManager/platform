<?php

declare(strict_types=1);

namespace Fixture\Demo;

use RdKafka\KafkaConsumer;

final class DynamicClose
{
    public function close(KafkaConsumer $consumer): void
    {
        $method = 'close';
        $consumer->{$method}();
    }
}
