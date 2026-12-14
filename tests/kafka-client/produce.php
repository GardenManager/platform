<?php

declare(strict_types=1);

use RdKafka\Message;
use RdKafka\Producer;
use Symfony\Component\Messenger\Envelope;

require __DIR__ . '/common.php';

[, $client, $mode] = $argv;
$topic = $mode === 'missing' ? 'missing' : $client;
$conf = configuration();
$conf->set('enable.idempotence', 'true');
$conf->set('acks', 'all');
$conf->set('message.timeout.ms', '10000');

$stopping = stopOnTerm();
$reports = [];
$conf->setDrMsgCb(static function (Producer $producer, Message $message) use (&$reports, $mode): void {
    $id = $message->payload;
    printf("delivery %s error=%d partition=%d offset=%d\n", $id, $message->err, $message->partition, $message->offset);
    if ($mode === 'crash' && $id === 'second' && $message->err === RD_KAFKA_RESP_ERR_NO_ERROR) {
        // The broker answered, but the caller has not recorded the confirmation yet.
        fflush(STDOUT);
        posix_kill(getmypid(), SIGKILL);
    }
    if ($mode === 'term') {
        posix_kill(getmypid(), SIGTERM);
    }
    $reports[$id] = $message->err;
});

if ($client === 'koco') {
    $sender = sender($conf, $topic);
} else {
    $producer = new Producer($conf);
    $destination = $producer->newTopic($topic);
}
$batch = $mode === 'term' ? ['third', 'fourth'] : ['first', 'second', 'third'];
foreach ($batch as $id) {
    $record = new Record($id);
    if ($client === 'koco') {
        $sender->send(new Envelope($record));
    } else {
        $destination->producev(RD_KAFKA_PARTITION_UA, 0, $id, KEY, $record->headers());
        check($producer->flush(15000) === RD_KAFKA_RESP_ERR_NO_ERROR, 'Flush timed out');
    }

    check(isset($reports[$id]), "Missing report for $id");
    if ($mode === 'missing') {
        check($reports[$id] === RD_KAFKA_RESP_ERR__MSG_TIMED_OUT, 'Expected a delivery timeout for a missing topic');
        echo "Return without exception despite failed delivery\n";
        exit(0);
    }
    check($reports[$id] === RD_KAFKA_RESP_ERR_NO_ERROR, "Failed delivery of $id");
    echo "confirmed $id\n";
    if ($stopping()) {
        check($mode === 'term' && $id === 'third', 'Unexpected stop');
        echo "SIGTERM: flush finished before exit\n";
        exit(0);
    }
}
throw new RuntimeException('Producer survived the crash point');
