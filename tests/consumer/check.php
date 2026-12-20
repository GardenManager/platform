<?php

declare(strict_types=1);

// The client of tests/consumer/check.sh, in the consumer-check container: php check.php <action> [arguments]
//   setup                          creates the inbox and consumer_sample of platform_test, with an inbox row 2 days old
//   produce <batch> <kind> [arg]   produces a batch of records to the topic, of one kind:
//       ok <aggregates> <versions>   the versions of each aggregate, interleaved, in two tenants
//       twice                        one event, produced twice
//       retry                        versions 1 to 3 of an aggregate, whose first fails twice
//       foreign                      an event whose handler writes into another tenant, then an ordinary one
//       invalid                      an event without a tenant, a value that is no JSON, then an ordinary event
//       unprocessable                an event its handler refuses
//       slow <milliseconds>          an event whose handler takes that long
//       outage <failures>            an event whose handler meets that many transient failures
//   handled <batch> <seconds>      waits until every event of the batch to handle has its row in consumer_sample
//   once <batch>                   each such event has one sample row and one inbox row, each aggregate in version order
//   unhandled <batch>              the refused events of the batch have no sample row and no inbox row in any tenant
//   dead-letters <batch>           the dead-letter topic holds each refused record once, unchanged, with its headers
//   trace <batch>                  the sample rows carry the trace id of the batch, and VictoriaTraces consumer spans
//                                  whose parent is the span of the traceparent of the batch
//   attempts <batch> <failures>    VictoriaTraces holds the consumer span of the one record of the batch, with the
//                                  number of its failed attempts and the exceptions of the first ones and the last
//   committed <batch> <seconds>    waits until the group committed the offset after each record of the batch
//   pruned <seconds>               waits until the inbox row older than the retention is gone
//   metrics                        VictoriaMetrics holds the counters and the lag of the consumer
//   alert <name> pending|firing|inactive <seconds> [<label>=<value> ...]
//                                  waits until vmalert reports an alert of the consumers with those labels in that state
//   fired <name> <seconds>         prints how many evaluations of the last seconds found the alert firing
//   log-lines [<source>:<level> ...]
//                                  checks the log of a consumer on the standard input: JSON lines of the service, those
//                                  of librdkafka with their facility and those of the OpenTelemetry SDK with their source,
//                                  and one for each pair of a facility of librdkafka or opentelemetry and a level

use GardenManager\Platform\Messaging\Consumer\Consumer;
use GardenManager\Platform\Messaging\Contract\EventSchema;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\Samples;
use GardenManager\Platform\Messaging\Tests\Fixture\InboxTables;
use GardenManager\Platform\Messaging\Tests\Fixture\LogLines;
use GardenManager\Platform\Messaging\Tests\Fixture\OutboxTable;
use Opis\JsonSchema\Validator;
use RdKafka\Conf;
use RdKafka\KafkaConsumer;
use RdKafka\Message;
use RdKafka\Producer;
use RdKafka\TopicPartition;
use Symfony\Component\Uid\Ulid;

require '/srv/gm/packages/platform-messaging/vendor/autoload.php';

const PARTITIONS = 3;
const GROUP = 'consumer-check';
const DEAD_LETTERS = OutboxTable::TOPIC . '.dlq';
const OLD_INBOX_ROW = '019b2a35-5f30-0000-0000-000000000001';

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function wait_until(int $seconds, callable $condition, string $failure): void
{
    $deadline = microtime(true) + $seconds;
    while (!$condition()) {
        if (microtime(true) > $deadline) {
            fail($failure);
        }
        usleep(200_000);
    }
}

/**
 * @return array{traceparent: string, records: list<array<string, mixed>>}
 */
function batch(string $name): array
{
    $file = getenv('STATE_DIR') . '/' . $name . '.json';
    $batch = is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : null;

    return is_array($batch) ? $batch : fail("No batch $name was produced.");
}

/**
 * The records of a batch whose events the handler is to write.
 *
 * @param array{traceparent: string, records: list<array<string, mixed>>} $batch
 *
 * @return list<array<string, mixed>>
 */
function to_handle(array $batch): array
{
    return array_values(array_filter($batch['records'], static fn(array $record): bool => 'handled' === $record['expect']));
}

/**
 * @param array{traceparent: string, records: list<array<string, mixed>>} $batch
 *
 * @return list<array<string, mixed>>
 */
function refused(array $batch): array
{
    return array_values(array_filter($batch['records'], static fn(array $record): bool => str_starts_with((string) $record['expect'], 'dead:')));
}

/**
 * The rows of a table of platform_test for these event ids, in every tenant.
 *
 * @param list<string> $ids ULIDs
 *
 * @return list<array<string, mixed>>
 */
function rows(string $table, array $ids): array
{
    if ([] === $ids) {
        return [];
    }
    $system = OutboxTable::system();
    try {
        $query = $system->createQueryBuilder()->select('*')->from($table)->where('id IN (:ids)');
        if ('consumer_sample' === $table) {
            $query->orderBy('handled');
        }

        return $query
            ->setParameter('ids', array_map(static fn(string $id): string => Ulid::fromString($id)->toRfc4122(), $ids), Doctrine\DBAL\ArrayParameterType::STRING)
            ->executeQuery()
            ->fetchAllAssociative();
    } finally {
        $system->close();
    }
}

/**
 * Every record of a topic, in the order of each partition.
 *
 * @return list<Message>
 */
function records(string $topic): array
{
    $conf = new Conf();
    $conf->set('bootstrap.servers', (string) getenv('KAFKA_BROKERS'));
    $conf->set('group.id', 'consumer-check-reader-' . bin2hex(random_bytes(6)));
    $conf->set('enable.auto.commit', 'false');
    $conf->set('enable.partition.eof', 'true');
    $consumer = new KafkaConsumer($conf);
    $partitions = [];
    for ($partition = 0; $partition < PARTITIONS; ++$partition) {
        $partitions[] = new TopicPartition($topic, $partition, RD_KAFKA_OFFSET_BEGINNING);
    }
    $consumer->assign($partitions);
    $records = [];
    $ended = [];
    $deadline = microtime(true) + 60;
    while (count($ended) < PARTITIONS) {
        if (microtime(true) > $deadline) {
            fail("Reading $topic took longer than 60 s.");
        }
        $message = $consumer->consume(1000);
        if (RD_KAFKA_RESP_ERR__PARTITION_EOF === $message->err) {
            $ended[$message->partition] = true;
        } elseif (RD_KAFKA_RESP_ERR_NO_ERROR === $message->err) {
            unset($ended[$message->partition]);
            $records[] = $message;
        } elseif (RD_KAFKA_RESP_ERR__TIMED_OUT !== $message->err) {
            fail("Reading $topic failed: " . $message->errstr());
        }
    }
    // Returning releases the consumer, which closes and destroys it; KafkaConsumer::close() would leave its threads running.
    return $records;
}

/**
 * The latest sample of each series a query of VictoriaMetrics finds, by its labels.
 *
 * @return list<array{labels: array<string, string>, value: float}>
 */
function metric(string $query): array
{
    // Without latency_offset an instant query hides the samples of the last 30 s and answers older ones.
    $answer = file_get_contents(getenv('METRICS_URL') . '/api/v1/query?' . http_build_query(['query' => $query, 'latency_offset' => '1ms']));
    $body = false === $answer ? null : json_decode($answer, true, flags: JSON_THROW_ON_ERROR);
    $samples = [];
    foreach (is_array($body) ? $body['data']['result'] ?? [] : [] as $result) {
        $samples[] = ['labels' => $result['metric'], 'value' => (float) $result['value'][1]];
    }

    return $samples;
}

/**
 * The pending and firing alerts of a rule for the service of the consumers, with the given labels.
 *
 * @param array<string, string> $labels
 *
 * @return list<array<mixed>>
 */
function alerts(string $name, array $labels): array
{
    $answer = file_get_contents(getenv('VMALERT_URL') . '/api/v1/alerts');
    $body = false === $answer ? null : json_decode($answer, true, flags: JSON_THROW_ON_ERROR);
    $labels += ['service.name' => (string) getenv('OTEL_SERVICE_NAME')];

    return array_values(array_filter(
        is_array($body) && is_array($body['data']['alerts'] ?? null) ? $body['data']['alerts'] : [],
        static fn(mixed $alert): bool => is_array($alert) && $name === ($alert['name'] ?? null) && is_array($alert['labels'] ?? null)
            && $labels == array_intersect_key($alert['labels'], $labels),
    ));
}

/**
 * The traceparent of a new trace, the span of the producing request as its parent.
 */
function traceparent(): string
{
    return sprintf('00-%s-%s-01', bin2hex(random_bytes(16)), bin2hex(random_bytes(8)));
}

/**
 * A sample event in a tenant, steered by its details.
 *
 * @param array{reason: string, labels: list<string>}|null $details
 *
 * @return array<string, mixed>
 */
function sample(Ulid $tenant, Ulid $aggregate, int $version, string $traceparent, ?array $details = null): array
{
    $data = ['resourceId' => $aggregate->toBase32()];
    if (null !== $details) {
        $data['details'] = $details;
    }

    return Samples::event($aggregate, $version, ['tenant' => $tenant->toBase32(), 'traceparent' => $traceparent, 'data' => $data]);
}

/**
 * The consumer spans of a trace in VictoriaTraces, as its Jaeger API answers them.
 *
 * @return list<array<string, mixed>>
 */
function consumer_spans(string $traceId): array
{
    $answer = @file_get_contents(getenv('TRACES_URL') . '/select/jaeger/api/traces/' . $traceId);
    $body = false === $answer ? null : json_decode($answer, true);
    $trace = is_array($body) ? $body['data'][0] ?? null : null;

    return array_values(array_filter(is_array($trace) ? $trace['spans'] ?? [] : [], static fn(array $span): bool => 'process ' . OutboxTable::TOPIC === $span['operationName']));
}

/**
 * Produces the records as the relay does, keyed by the aggregate, and notes the partition and offset of each.
 *
 * @param list<array{value: string, key: string, expect: string, event: array<string, mixed>|null, attempts?: int}> $records
 *
 * @return list<array<string, mixed>>
 */
function produce(array $records, string $traceparent): array
{
    $reports = [];
    $conf = new Conf();
    $conf->set('bootstrap.servers', (string) getenv('KAFKA_BROKERS'));
    $conf->set('enable.idempotence', 'true');
    $conf->set('acks', 'all');
    $conf->set('partitioner', 'murmur2_random');
    $conf->setDrMsgCb(static function (Producer $producer, Message $message) use (&$reports): void {
        $reports[(int) $message->opaque] = $message;
    });
    $producer = new Producer($conf);
    $topic = $producer->newTopic(OutboxTable::TOPIC);
    foreach ($records as $index => $record) {
        $topic->producev(RD_KAFKA_PARTITION_UA, 0, $record['value'], $record['key'], ['traceparent' => $traceparent, 'content-type' => 'application/cloudevents+json; charset=UTF-8'], 0, (string) $index);
        // One at a time, so the records of one key keep their order.
        $producer->flush(10_000);
    }
    $produced = [];
    foreach ($records as $index => $record) {
        $report = $reports[$index] ?? fail("No delivery report of record $index.");
        if (RD_KAFKA_RESP_ERR_NO_ERROR !== $report->err) {
            fail('The broker refused a record: ' . $report->errstr());
        }
        $event = $record['event'];
        $produced[] = [
            'id' => is_array($event) ? $event['id'] : null,
            'tenant' => is_array($event) ? $event['tenant'] : null,
            'aggregate' => is_array($event) ? $event['subject'] : null,
            'version' => is_array($event) ? $event['aggregateversion'] : null,
            'partition' => $report->partition,
            'offset' => $report->offset,
            'key' => $record['key'],
            'value' => base64_encode($record['value']),
            'expect' => $record['expect'],
            'attempts' => $record['attempts'] ?? 0,
        ];
    }

    return $produced;
}

/**
 * @param array<string, mixed> $event
 * @param 'handled'|'dead:schema-invalid'|'dead:retries-exhausted'|'dead:unprocessable' $expect
 *
 * @return array{value: string, key: string, expect: string, event: array<string, mixed>, attempts: int}
 */
function record(array $event, string $expect = 'handled', int $attempts = 0): array
{
    return ['value' => json_encode($event, JSON_THROW_ON_ERROR), 'key' => (string) $event['subject'], 'expect' => $expect, 'event' => $event, 'attempts' => $attempts];
}

$action = $argv[1] ?? fail('Usage: check.php <action> [arguments]');
switch ($action) {
    case 'setup':
        InboxTables::create();
        $system = OutboxTable::system();
        $system->insert('inbox', ['tenant_id' => new Ulid()->toRfc4122(), 'id' => OLD_INBOX_ROW, 'type' => OutboxTable::TYPE, 'processed_at' => new DateTimeImmutable('-2 days')], ['processed_at' => 'datetimetz_immutable']);
        $system->close();
        echo "The inbox of platform_test holds one row of two days ago.\n";
        break;

    case 'produce':
        [, , $name, $kind] = $argv + [3 => ''];
        $traceparent = traceparent();
        $tenants = [new Ulid(), new Ulid()];
        $records = [];
        switch ($kind) {
            case 'ok':
                $aggregates = (int) ($argv[4] ?? 1);
                $versions = (int) ($argv[5] ?? 1);
                $ids = array_map(static fn(): Ulid => new Ulid(), range(1, $aggregates));
                for ($version = 1; $version <= $versions; ++$version) {
                    foreach ($ids as $index => $aggregate) {
                        $records[] = record(sample($tenants[$index % 2], $aggregate, $version, $traceparent));
                    }
                }
                break;
            case 'twice':
                $event = record(sample($tenants[0], new Ulid(), 1, $traceparent));
                $records = [$event, $event];
                break;
            case 'retry':
                $aggregate = new Ulid();
                $records[] = record(sample($tenants[0], $aggregate, 1, $traceparent, ['reason' => 'fail-twice', 'labels' => []]));
                $records[] = record(sample($tenants[0], $aggregate, 2, $traceparent));
                $records[] = record(sample($tenants[0], $aggregate, 3, $traceparent));
                break;
            case 'foreign':
                $records[] = record(sample($tenants[0], new Ulid(), 1, $traceparent, ['reason' => 'other-tenant', 'labels' => [$tenants[1]->toBase32()]]), 'dead:retries-exhausted', 5);
                $records[] = record(sample($tenants[0], new Ulid(), 1, $traceparent));
                break;
            case 'invalid':
                $event = sample($tenants[0], new Ulid(), 1, $traceparent);
                unset($event['tenant']);
                $records[] = record($event, 'dead:schema-invalid');
                $records[] = ['value' => 'not json', 'key' => 'garbage', 'expect' => 'dead:undecodable', 'event' => null, 'attempts' => 0];
                $records[] = record(sample($tenants[0], new Ulid(), 1, $traceparent));
                break;
            case 'unprocessable':
                $records[] = record(sample($tenants[0], new Ulid(), 1, $traceparent, ['reason' => 'unprocessable', 'labels' => []]), 'dead:unprocessable', 1);
                break;
            case 'slow':
                $records[] = record(sample($tenants[0], new Ulid(), 1, $traceparent, ['reason' => 'slow', 'labels' => [(string) (int) ($argv[4] ?? 1000)]]));
                break;
            case 'outage':
                $records[] = record(sample($tenants[0], new Ulid(), 1, $traceparent, ['reason' => 'transient', 'labels' => [(string) (int) ($argv[4] ?? 1)]]));
                break;
            default:
                fail("Unknown kind of batch $kind.");
        }
        $produced = produce($records, $traceparent);
        file_put_contents(getenv('STATE_DIR') . '/' . $name . '.json', json_encode(['traceparent' => $traceparent, 'records' => $produced], JSON_THROW_ON_ERROR));
        printf("Produced %d records of the batch %s.\n", count($produced), $name);
        break;

    case 'handled':
        [, , $name, $seconds] = $argv + [3 => '60'];
        $ids = array_values(array_unique(array_column(to_handle(batch($name)), 'id')));
        wait_until((int) $seconds, static fn(): bool => count(rows('consumer_sample', $ids)) >= count($ids), sprintf('The events of %s were not all handled within %d s.', $name, $seconds));
        printf("The %d events of %s to handle were handled.\n", count($ids), $name);
        break;

    case 'once':
        $name = $argv[2] ?? fail('Usage: check.php once <batch>');
        $records = to_handle(batch($name));
        $ids = array_values(array_unique(array_column($records, 'id')));
        $samples = rows('consumer_sample', $ids);
        $inbox = rows('inbox', $ids);
        foreach ($ids as $id) {
            $uuid = Ulid::fromString($id)->toRfc4122();
            $handled = count(array_filter($samples, static fn(array $row): bool => $row['id'] === $uuid));
            $claimed = count(array_filter($inbox, static fn(array $row): bool => $row['id'] === $uuid));
            if (1 !== $handled || 1 !== $claimed) {
                fail("The event $id has $handled sample rows and $claimed inbox rows, expected one of each.");
            }
        }
        $versions = [];
        foreach ($samples as $row) {
            $previous = $versions[$row['aggregate']] ?? 0;
            if ($row['version'] !== $previous + 1) {
                fail(sprintf('Version %d of %s was handled after version %d.', $row['version'], $row['aggregate'], $previous));
            }
            $versions[$row['aggregate']] = $row['version'];
        }
        $tenants = array_column($records, 'tenant', 'id');
        foreach ($samples as $row) {
            if ($row['tenant_id'] !== Ulid::fromString((string) $tenants[Ulid::fromRfc4122($row['id'])->toBase32()])->toRfc4122()) {
                fail(sprintf('The event %s was handled outside its tenant.', $row['id']));
            }
        }
        printf("Each of the %d events of %s was handled once in its tenant, each aggregate in version order.\n", count($ids), $name);
        break;

    case 'unhandled':
        $name = $argv[2] ?? fail('Usage: check.php unhandled <batch>');
        $ids = array_values(array_filter(array_column(refused(batch($name)), 'id'), is_string(...)));
        if ([] !== rows('consumer_sample', $ids) || [] !== rows('inbox', $ids)) {
            fail("A refused event of $name left a row.");
        }
        printf("The %d refused events of %s left no row in any tenant.\n", count($ids), $name);
        break;

    case 'dead-letters':
        $name = $argv[2] ?? fail('Usage: check.php dead-letters <batch>');
        $batch = batch($name);
        $schema = EventSchema::read('/srv/gm/contracts/events/dead-letter.headers.schema.json');
        $letters = records(DEAD_LETTERS);
        foreach (refused($batch) as $record) {
            $matches = array_values(array_filter($letters, static fn(Message $letter): bool => ($letter->headers['dlq-topic'] ?? null) === OutboxTable::TOPIC
                && ($letter->headers['dlq-partition'] ?? null) === (string) $record['partition']
                && ($letter->headers['dlq-offset'] ?? null) === (string) $record['offset']));
            $position = sprintf('%d@%d', $record['partition'], $record['offset']);
            if (1 !== count($matches)) {
                fail(sprintf('The dead-letter topic has %d records of %s, expected one.', count($matches), $position));
            }
            $letter = $matches[0];
            $headers = $letter->headers ?? [];
            if ($letter->payload !== base64_decode((string) $record['value'], true) || $letter->key !== $record['key']) {
                fail("The dead letter of $position is not the original record.");
            }
            if (($headers['traceparent'] ?? null) !== $batch['traceparent']) {
                fail("The dead letter of $position lost the headers of the original record.");
            }
            $expected = ['dlq-reason' => substr((string) $record['expect'], 5), 'dlq-group' => GROUP, 'dlq-attempts' => (string) $record['attempts']];
            if (array_intersect_key($headers, $expected) != $expected) {
                fail(sprintf('The dead letter of %s has the headers %s, expected %s.', $position, json_encode($headers), json_encode($expected)));
            }
            if (!new Validator()->validate((object) $headers, $schema)->isValid()) {
                fail(sprintf('The headers of the dead letter of %s break the contract: %s', $position, json_encode($headers)));
            }
        }
        printf("The dead-letter topic holds each of the %d refused records of %s once, unchanged, with its headers.\n", count(refused($batch)), $name);
        break;

    case 'trace':
        $name = $argv[2] ?? fail('Usage: check.php trace <batch>');
        $batch = batch($name);
        [, $traceId, $parentId] = explode('-', $batch['traceparent']);
        $ids = array_values(array_unique(array_column(to_handle($batch), 'id')));
        foreach (rows('consumer_sample', $ids) as $row) {
            if ($row['trace_id'] !== $traceId) {
                fail(sprintf('The event %s was handled in the trace %s, not %s.', $row['id'], $row['trace_id'], $traceId));
            }
        }
        $records = count($batch['records']);
        $spans = [];
        wait_until(30, static function () use ($traceId, $records, &$spans): bool {
            $spans = consumer_spans($traceId);

            return count($spans) >= $records;
        }, "VictoriaTraces does not hold a consumer span of each record of the trace $traceId.");
        foreach ($spans as $span) {
            $parents = array_column(array_filter($span['references'] ?? [], static fn(array $reference): bool => 'CHILD_OF' === $reference['refType']), 'spanID');
            if ([$parentId] !== $parents) {
                fail(sprintf('The consumer span %s is a child of %s, not of %s.', $span['spanID'], json_encode($parents), $parentId));
            }
        }
        printf("The %d events of %s were handled in their trace, in %d consumer spans whose parent is the producing span.\n", count($ids), $name, count($spans));
        break;

    case 'attempts':
        [, , $name, $failures] = $argv + [3 => '', 4 => '0'];
        $failures = (int) $failures;
        [, $traceId] = explode('-', batch($name)['traceparent']);
        $spans = [];
        wait_until(30, static function () use ($traceId, &$spans): bool {
            $spans = consumer_spans($traceId);

            return [] !== $spans;
        }, "VictoriaTraces does not hold the consumer span of the trace $traceId.");
        if (1 !== count($spans)) {
            fail(sprintf('The trace %s holds %d consumer spans, not one.', $traceId, count($spans)));
        }
        $span = $spans[0];
        $tags = array_column($span['tags'] ?? [], 'value', 'key');
        if ($failures !== (int) ($tags[Consumer::FAILED_ATTEMPTS] ?? -1)) {
            fail(sprintf('The consumer span of %s counts %s failed attempts, not %d.', $name, json_encode($tags[Consumer::FAILED_ATTEMPTS] ?? null), $failures));
        }
        $logs = $span['logs'] ?? [];
        usort($logs, static fn(array $a, array $b): int => $a['timestamp'] <=> $b['timestamp']);
        $attempts = [];
        foreach ($logs as $log) {
            $fields = array_column($log['fields'] ?? [], 'value', 'key');
            if (isset($fields['exception.type'])) {
                $attempts[] = (int) ($fields[Consumer::ATTEMPT] ?? 0);
            }
        }
        $expected = range(1, min($failures, Consumer::RECORDED_FAILURES));
        if ($failures > Consumer::RECORDED_FAILURES) {
            $expected[] = $failures;
        }
        if ($expected !== $attempts) {
            fail(sprintf('The consumer span of %s holds the exceptions of the attempts %s, not %s.', $name, json_encode($attempts), json_encode($expected)));
        }
        printf("The consumer span of %s counts %d failed attempts and holds the exceptions of the attempts %s.\n", $name, $failures, implode(', ', $attempts));
        break;

    case 'committed':
        [, , $name, $seconds] = $argv + [3 => '30'];
        $wanted = [];
        foreach (batch($name)['records'] as $record) {
            $wanted[$record['partition']] = max($wanted[$record['partition']] ?? 0, $record['offset'] + 1);
        }
        $conf = new Conf();
        $conf->set('bootstrap.servers', (string) getenv('KAFKA_BROKERS'));
        $conf->set('group.id', GROUP);
        $observer = new KafkaConsumer($conf);
        $committed = [];
        wait_until((int) $seconds, static function () use ($observer, $wanted, &$committed): bool {
            $partitions = array_map(static fn(int $partition): TopicPartition => new TopicPartition(OutboxTable::TOPIC, $partition), array_keys($wanted));
            $committed = [];
            foreach ($observer->getCommittedOffsets($partitions, 10_000) as $partition) {
                $committed[$partition->getPartition()] = $partition->getOffset();
            }
            foreach ($wanted as $partition => $offset) {
                if (($committed[$partition] ?? -1) < $offset) {
                    return false;
                }
            }

            return true;
        }, sprintf('The group did not commit %s within %d s: %s.', json_encode($wanted), $seconds, json_encode($committed)));
        // Releasing the observer closes and destroys it; KafkaConsumer::close() would leave its threads running.
        unset($observer);
        printf("The group committed the offset after each record of %s.\n", $name);
        break;

    case 'pruned':
        $seconds = (int) ($argv[2] ?? 30);
        wait_until($seconds, static fn(): bool => [] === rows('inbox', [Ulid::fromRfc4122(OLD_INBOX_ROW)->toBase32()]), "The inbox row of two days ago is still there after $seconds s.");
        echo "The consumer deleted the inbox row older than its retention.\n";
        break;

    case 'metrics':
        $expected = [
            'handled' => '{__name__="consumer.processed", outcome="handled"}',
            'duplicate' => '{__name__="consumer.processed", outcome="duplicate"}',
            'retried' => '{__name__="consumer.retried"}',
            'dead-lettered' => '{__name__="consumer.dead_lettered"}',
            'lag' => '{__name__="consumer.lag"}',
        ];
        foreach ($expected as $what => $query) {
            wait_until(30, static fn(): bool => [] !== metric($query), "VictoriaMetrics shows no $what records of the consumer.");
        }
        $reasons = array_unique(array_map(static fn(array $sample): string => $sample['labels']['reason'] ?? '', metric($expected['dead-lettered'])));
        sort($reasons);
        if (['retries-exhausted', 'schema-invalid', 'undecodable', 'unprocessable'] !== $reasons) {
            fail('VictoriaMetrics shows the dead letters of ' . json_encode($reasons));
        }
        echo "VictoriaMetrics shows the handled, duplicate, retried and dead-lettered records and the lag of the consumer.\n";
        break;

    case 'alert':
        [, , $name, $state, $seconds] = $argv + [null, null, '', '', '60'];
        $labels = [];
        foreach (array_slice($argv, 5) as $pair) {
            [$label, $value] = explode('=', $pair, 2) + [1 => ''];
            $labels[$label] = $value;
        }
        $last = [];
        wait_until((int) $seconds, static function () use ($name, $state, $labels, &$last): bool {
            $last = alerts($name, $labels);
            if ('inactive' === $state) {
                return [] === $last;
            }

            return [] !== array_filter($last, static fn(array $alert): bool => $state === ($alert['state'] ?? null));
        }, sprintf('The alert %s %s is not %s within %d s: %s', $name, json_encode($labels), $state, $seconds, json_encode($last)));
        echo "The alert $name ", json_encode($labels), " is $state.\n";
        break;

    case 'fired':
        [, , $name, $seconds] = $argv + [null, null, '', '60'];
        $query = sprintf('count_over_time(ALERTS{alertname="%s", alertstate="firing"}[%ds])', $name, (int) $seconds);
        echo (int) array_sum(array_column(metric($query), 'value')), "\n";
        break;

    case 'log-lines':
        try {
            echo LogLines::check((string) stream_get_contents(STDIN), array_values(array_slice($argv, 2))), "\n";
        } catch (RuntimeException $exception) {
            fail($exception->getMessage());
        }
        break;

    default:
        fail("Unknown action $action.");
}
