<?php

declare(strict_types=1);

use RdKafka\KafkaConsumer;
use RdKafka\TopicPartition;

require __DIR__ . '/common.php';

// librdkafka returns this offset for a new group. The PHP extension omits the constant.
const NO_COMMIT = -1001;

[, $client, $mode] = $argv;
$stopping = stopOnTerm();
$conf = configuration();
$conf->set('group.id', "probe-$client");
$conf->set('enable.auto.commit', 'false');
$conf->set('enable.auto.offset.store', 'false');
$conf->set('auto.offset.reset', 'earliest');
$observer = new KafkaConsumer($conf);
$committed = static function () use ($observer, $client): int {
    $offset = $observer->getCommittedOffsets([new TopicPartition($client, 0)], 10000)[0]->getOffset();
    echo "group offset $offset\n";

    return $offset;
};

if ($client === 'koco') {
    $receiver = receiver($conf, $client);
} else {
    $consumer = new KafkaConsumer($conf);
    $consumer->subscribe([$client]);
}

$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE handled (id TEXT PRIMARY KEY)');
$insert = $db->prepare('INSERT INTO handled VALUES (?)');
$expected = $mode === 'term' ? ['first'] : ['second', 'third'];
$next = $mode === 'term' ? 0 : 1;
$deadline = time() + 40;
while (!$stopping()) {
    check(time() < $deadline, 'Consumer deadline exceeded');
    if ($client === 'koco') {
        $envelope = $receiver->get()[0] ?? null;
        if ($envelope === null) {
            continue;
        }
        $record = $envelope->getMessage();
    } else {
        $message = $consumer->consume(250);
        if ($message->err === RD_KAFKA_RESP_ERR__TIMED_OUT) {
            continue;
        }
        check($message->err === RD_KAFKA_RESP_ERR_NO_ERROR, $message->errstr());
        $record = Record::read($message->payload, $message->key, $message->headers);
    }

    check($record->id === array_shift($expected), "Unexpected record: $record->id");
    for ($attempt = 1; ; ++$attempt) {
        $db->beginTransaction();
        $insert->execute([$record->id]);
        if ($mode === 'term' && $attempt === 1) {
            $db->rollBack();
            check($committed() === NO_COMMIT, 'Offset committed on rollback');
            echo "rolled back $record->id, retrying in place\n";
            continue;
        }
        if ($mode === 'term') {
            posix_kill(getmypid(), SIGTERM);
            check($stopping(), 'Missed SIGTERM');
        }
        check($committed() === ($next === 0 ? NO_COMMIT : $next), 'Offset advanced before commit');
        $db->commit();
        break;
    }

    if ($client === 'koco') {
        $receiver->ack($envelope);
    } else {
        $consumer->commit($message);
    }
    ++$next;
    check($committed() === $next, 'Wrong group offset');
    echo "handled $record->id, trace continued, committed offset $next\n";
    if ($mode === 'restart' && $expected === []) {
        break;
    }
}
check($expected === [], 'Stopped before processing the expected records');
$observer->queryWatermarkOffsets($client, 0, $low, $high, 10000);
check($low === 0 && $high === 3, 'Expected exactly three records after producer shutdown');
// Releasing the consumers closes and destroys them; KafkaConsumer::close() would leave their threads running.
unset($consumer, $committed, $observer);
