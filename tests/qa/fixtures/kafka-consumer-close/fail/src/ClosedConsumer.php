<?php

declare(strict_types=1);

namespace Fixture\Demo;

use RdKafka\Conf;
use RdKafka\KafkaConsumer;

final class ClosedConsumer
{
    public function read(Conf $conf): void
    {
        $consumer = new KafkaConsumer($conf);
        $consumer->close();
    }
}
