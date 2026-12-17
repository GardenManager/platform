<?php

declare(strict_types=1);

namespace Fixture\Demo;

use RdKafka\Conf;
use RdKafka\KafkaConsumer;

final class ShutdownClose
{
    public function observe(Conf $conf): KafkaConsumer
    {
        $consumer = new KafkaConsumer($conf);
        register_shutdown_function($consumer->close(...));

        return $consumer;
    }
}
