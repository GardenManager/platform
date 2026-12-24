<?php

declare(strict_types=1);

// The client of tests/audit-consumer/check.sh, in the audit-consumer-check container: php check.php <action> [arguments]
//   produce <batch> <kind> [count]   produces a batch of records to audit.events.v1, as the relay does, of one kind:
//       changes                        a creation, a change and a deletion in each of two tenants and a change by a
//                                      service for a user, each in a trace of its own
//       twice                          one event, produced twice
//       once                           one event
//       resend <earlier batch>         the records of an earlier batch again, as they were
//       invalid                        an audit event without a time, a value that is no JSON, then a valid event,
//                                      all to partition 0
//       unpartitioned                  an event of a month without a partition, then a valid event, both to partition 0
//       missing                        an event of the month after the next, which has no partition until the
//                                      partition job runs, then one of a month past the retention with the same key,
//                                      so that their dead letters share a partition, both to partition 0
//       ahead                          an event of the third month after the current one, to partition 0
//       ordered <count>                that many events, all to partition 0
//   entries <batch> <seconds>        waits until each event of the batch to record, or to record once replayed, has an
//                                    entry, then checks that it has one, in the log of its tenant or of the cell, with the
//                                    values and the trace id of its event
//   ordered <batch>                  the entries of the batch were recorded in the order of their offsets
//   unrecorded <batch>               the refused events of the batch have no entry and no inbox row
//   forget <batch>                   deletes the inbox rows of the events of the batch, as the retention of the inbox does
//   claimed <batch>                  the inbox holds each event of the batch to record once, in its tenant
//   no-dead-letters <batch>          the dead-letter topic holds no record of the batch
//   dead-letters <batch>             the dead-letter topic holds each refused record once, unchanged, with its headers
//   replayed <batch>                 the topic holds each refused record of the batch to replay twice: the original and
//                                    its replay, with the same key, value and headers
//   unreplayed <batch> [left]        the topic holds each refused record of the batch once, or each one not to replay
//   committed <batch> <seconds>      waits until the group committed the offset after each record of the batch
//   uncommitted <batch> <seconds>    for that long, the group commits no record of the batch and dead-letters none
//   metrics                          VictoriaMetrics holds the handled, duplicate and dead-lettered records and the lag
//                                    of the group
//   replay-metrics <replayed> <left> <waiting>
//                                    VictoriaMetrics sums the dead letters the runs of the replay sent back, left and
//                                    stopped at to that many

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Platform\Messaging\Contract\EventSchema;
use Opis\JsonSchema\Validator;
use RdKafka\Conf;
use RdKafka\KafkaConsumer;
use RdKafka\Message;
use RdKafka\Producer;
use RdKafka\TopicPartition;
use Symfony\Component\Uid\Ulid;

require '/srv/gm/apps/audit/vendor/autoload.php';

const CONTRACTS = '/srv/gm/contracts/events';
const TOPIC = 'audit.events.v1';
const DEAD_LETTERS = TOPIC . '.dlq';
const PARTITIONS = 3;
const GROUP = 'audit.entries';
const REPLAY_GROUP = 'audit.replay';
const TYPE = 'audit.data.changed.v1';
const CELL_TYPE = 'audit.cell-data.changed.v1';
const LOGS = ['audit_entry', 'cell_audit_entry'];
const USER = 'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a';
const SERVICE = 'service:identity';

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

function system_connection(): Connection
{
    return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse((string) getenv('DATABASE_SYSTEM_URL')));
}

/**
 * @return list<array<string, mixed>>
 */
function batch(string $name): array
{
    $file = getenv('STATE_DIR') . '/' . $name . '.json';
    $batch = is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : null;

    return is_array($batch) ? $batch : fail("No batch $name was produced.");
}

/**
 * The records of a batch whose events are to be recorded, or to be recorded once replayed, once each.
 *
 * @param list<array<string, mixed>> $records
 *
 * @return array<string, array<string, mixed>> by event id
 */
function to_record(array $records): array
{
    $events = [];
    foreach ($records as $record) {
        if ('recorded' === $record['expect'] || true === ($record['replay'] ?? false)) {
            $events[$record['event']['id']] ??= $record;
        }
    }

    return $events;
}

/**
 * @param list<array<string, mixed>> $records
 *
 * @return list<array<string, mixed>>
 */
function refused(array $records): array
{
    return array_values(array_filter($records, static fn(array $record): bool => str_starts_with((string) $record['expect'], 'dead:')));
}

/**
 * The rows of a table for these event ids, in every tenant, as the system role.
 *
 * @param list<string> $ids ULIDs
 *
 * @return list<array<string, mixed>>
 */
function rows(string $table, string $column, array $ids): array
{
    if ([] === $ids) {
        return [];
    }
    $system = system_connection();
    try {
        $query = $system->createQueryBuilder()->select('*')->from($table)->where($column . ' IN (:ids)');
        if (in_array($table, LOGS, true)) {
            $query->addSelect("to_char(occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS') AS occurred_utc")->orderBy('id');
        }

        return $query
            ->setParameter('ids', array_map(static fn(string $id): string => Ulid::fromString($id)->toRfc4122(), $ids), ArrayParameterType::STRING)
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
    $conf->set('group.id', 'audit-consumer-check-reader-' . bin2hex(random_bytes(6)));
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
 * The dead letters of the records of a batch, by the position of their original.
 *
 * @param list<array<string, mixed>> $records
 *
 * @return array<string, list<Message>>
 */
function dead_letters(array $records): array
{
    $letters = records(DEAD_LETTERS);
    $found = [];
    foreach ($records as $record) {
        $position = $record['partition'] . '@' . $record['offset'];
        $found[$position] = array_values(array_filter($letters, static fn(Message $letter): bool => ($letter->headers['dlq-topic'] ?? null) === TOPIC
            && ($letter->headers['dlq-partition'] ?? null) === (string) $record['partition']
            && ($letter->headers['dlq-offset'] ?? null) === (string) $record['offset']));
    }

    return $found;
}

/**
 * The records of the topic that carry the value of a produced record, by its position.
 *
 * @param list<array<string, mixed>> $records
 *
 * @return array<string, list<Message>>
 */
function copies(array $records): array
{
    $all = records(TOPIC);
    $found = [];
    foreach ($records as $record) {
        $value = base64_decode((string) $record['value'], true);
        $found[$record['partition'] . '@' . $record['offset']] = array_values(array_filter($all, static fn(Message $message): bool => $message->payload === $value));
    }

    return $found;
}

/**
 * The committed offset of the group in each partition.
 *
 * @param list<int> $partitions
 *
 * @return array<int, int>
 */
function committed(array $partitions): array
{
    // Destroyed when PHP frees its statics at the exit; KafkaConsumer::close() would leave its threads running.
    static $observer = null;
    if (null === $observer) {
        $conf = new Conf();
        $conf->set('bootstrap.servers', (string) getenv('KAFKA_BROKERS'));
        $conf->set('group.id', GROUP);
        $observer = new KafkaConsumer($conf);
    }
    $committed = [];
    foreach ($observer->getCommittedOffsets(array_map(static fn(int $partition): TopicPartition => new TopicPartition(TOPIC, $partition), $partitions), 10_000) as $partition) {
        $committed[$partition->getPartition()] = $partition->getOffset();
    }

    return $committed;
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
 * The samples of a metric of the group of the audit consumer.
 *
 * @return list<array{labels: array<string, string>, value: float}>
 */
function of_group(string $name): array
{
    return array_values(array_filter(metric('{__name__="' . $name . '"}'), static fn(array $sample): bool => in_array(GROUP, $sample['labels'], true)));
}

/**
 * The traceparent of a request that made a change.
 */
function traceparent(): string
{
    return sprintf('00-%s-%s-01', bin2hex(random_bytes(16)), bin2hex(random_bytes(8)));
}

/**
 * An audit event of a change of a tenant, or for null of an organization of the cell, now and in a trace of its own.
 *
 * @param array<string, mixed> $before
 * @param array<string, mixed> $after
 * @param array<string, mixed> $changes attributes of the event to replace, null to remove one
 *
 * @return array<string, mixed>
 */
function event(?Ulid $tenant, string $action, array $before, array $after, array $changes = []): array
{
    $event = [
        'specversion' => '1.0',
        'id' => new Ulid()->toBase32(),
        'source' => 'urn:gm:audit',
        'type' => null === $tenant ? CELL_TYPE : TYPE,
        'subject' => new Ulid()->toRfc4122(),
        'time' => gmdate('Y-m-d\TH:i:s\Z'),
        'datacontenttype' => 'application/json',
        'tenant' => $tenant?->toBase32(),
        'actor' => USER,
        'aggregateversion' => 1,
        'traceparent' => traceparent(),
        'data' => [
            'action' => $action,
            'resourceType' => null === $tenant ? 'identity.organization' : 'identity.tenant',
            'resourceId' => ($tenant ?? new Ulid())->toRfc4122(),
            'before' => (object) $before,
            'after' => (object) $after,
        ],
    ];
    foreach ((null === $tenant ? ['tenant' => null] : []) + $changes as $name => $value) {
        if (null === $value) {
            unset($event[$name]);
        } else {
            $event[$name] = $value;
        }
    }

    return $event;
}

/**
 * @param array<string, mixed> $event
 * @param 'recorded'|'dead:schema-invalid'|'dead:retries-exhausted' $expect
 * @param bool $replay whether the replay of the dead letters sends its dead letter back to be recorded
 *
 * @return array{value: string, key: string, expect: string, event: array<string, mixed>, attempts: int, replay: bool}
 */
function record(array $event, string $expect = 'recorded', int $attempts = 0, bool $replay = false): array
{
    $violations = new EventSchema(CONTRACTS, (string) $event['type'])->violations(json_decode(json_encode($event, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR));
    if (('dead:schema-invalid' === $expect) !== (null !== $violations)) {
        fail(sprintf('The check produces an event the schema %s: %s', null === $violations ? 'accepts' : 'refuses', $violations));
    }

    return ['value' => json_encode($event, JSON_THROW_ON_ERROR), 'key' => (string) $event['subject'], 'expect' => $expect, 'event' => $event, 'attempts' => $attempts, 'replay' => $replay];
}

/**
 * Produces the records as the relay does, keyed by their subject, to the partition of the key or to $partition, and
 * notes the partition and offset of each.
 *
 * @param list<array{value: string, key: string, expect: string, event: array<string, mixed>|null, attempts: int, replay?: bool}> $records
 *
 * @return list<array<string, mixed>>
 */
function produce(array $records, int $partition = RD_KAFKA_PARTITION_UA): array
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
    $topic = $producer->newTopic(TOPIC);
    foreach ($records as $index => $record) {
        $traceparent = $record['event']['traceparent'] ?? null;
        $headers = ['content-type' => 'application/cloudevents+json; charset=UTF-8'] + (is_string($traceparent) ? ['traceparent' => $traceparent] : []);
        $topic->producev($partition, 0, $record['value'], $record['key'], $headers, 0, (string) $index);
        // One at a time, so that the records keep their order.
        $producer->flush(10_000);
    }
    $produced = [];
    foreach ($records as $index => $record) {
        $report = $reports[$index] ?? fail("No delivery report of record $index.");
        if (RD_KAFKA_RESP_ERR_NO_ERROR !== $report->err) {
            fail('The broker refused a record: ' . $report->errstr());
        }
        $produced[] = [
            'event' => json_decode(json_encode($record['event'], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
            'partition' => $report->partition,
            'offset' => $report->offset,
            'key' => $record['key'],
            'value' => base64_encode($record['value']),
            'expect' => $record['expect'],
            'attempts' => $record['attempts'],
            'replay' => $record['replay'] ?? false,
        ];
    }

    return $produced;
}

/**
 * The values an entry holds of the before or after of an event: none when it is empty.
 *
 * @return array<mixed>|null
 */
function values(mixed $values): ?array
{
    return is_array($values) && [] !== $values ? $values : null;
}

$action = $argv[1] ?? fail('Usage: check.php <action> [arguments]');
switch ($action) {
    case 'produce':
        [, , $name, $kind] = $argv + [3 => ''];
        $tenants = [new Ulid(), new Ulid()];
        $partition = RD_KAFKA_PARTITION_UA;
        $records = [];
        switch ($kind) {
            case 'changes':
                foreach ($tenants as $tenant) {
                    $records[] = record(event($tenant, 'create', [], ['name' => '[masked]', 'status' => 'active']));
                    $records[] = record(event($tenant, 'update', ['status' => 'active'], ['status' => 'suspended']));
                    $records[] = record(event($tenant, 'delete', ['name' => '[masked]', 'status' => 'suspended'], []));
                }
                $records[] = record(event($tenants[0], 'update', ['name' => '[masked]'], ['name' => '[masked]'], ['actor' => SERVICE, 'onbehalfof' => USER]));
                $records[] = record(event(null, 'create', [], ['name' => '[masked]', 'personalPrincipalId' => null]));
                break;
            case 'twice':
                $event = record(event($tenants[0], 'update', ['status' => 'active'], ['status' => 'suspended']));
                $records = [$event, $event];
                break;
            case 'once':
                $records[] = record(event($tenants[0], 'update', ['status' => 'active'], ['status' => 'suspended']));
                break;
            case 'resend':
                foreach (batch($argv[4] ?? fail('Usage: check.php produce <batch> resend <earlier batch>')) as $earlier) {
                    $value = base64_decode((string) $earlier['value'], true);
                    $records[] = ['value' => false === $value ? fail('A record of the earlier batch has no value.') : $value, 'key' => $earlier['key'], 'expect' => $earlier['expect'], 'event' => $earlier['event'], 'attempts' => $earlier['attempts']];
                }
                break;
            case 'invalid':
                $partition = 0;
                $records[] = record(event($tenants[0], 'update', ['status' => 'active'], ['status' => 'suspended'], ['time' => null]), 'dead:schema-invalid');
                $records[] = ['value' => 'not json', 'key' => 'garbage', 'expect' => 'dead:undecodable', 'event' => null, 'attempts' => 0];
                $records[] = record(event($tenants[0], 'update', ['status' => 'active'], ['status' => 'suspended']));
                break;
            case 'unpartitioned':
                $partition = 0;
                $records[] = record(event($tenants[0], 'update', ['status' => 'active'], ['status' => 'suspended'], ['time' => '2001-01-01T00:00:00Z']), 'dead:retries-exhausted', 5);
                $records[] = record(event($tenants[0], 'update', ['status' => 'suspended'], ['status' => 'active']));
                break;
            case 'missing':
                $partition = 0;
                $month = new DateTimeImmutable('first day of +2 months noon', new DateTimeZone('UTC'));
                $waits = record(event($tenants[0], 'update', ['status' => 'active'], ['status' => 'suspended'], ['time' => $month->format('Y-m-d\TH:i:s\Z')]), 'dead:retries-exhausted', 5, true);
                $behind = record(event($tenants[0], 'update', ['status' => 'suspended'], ['status' => 'active'], ['time' => '2001-01-01T00:00:00Z']), 'dead:retries-exhausted', 5);
                // The producer of dead letters partitions by the key, so both land in one partition of the dead-letter topic.
                $behind['key'] = $waits['key'];
                $records = [$waits, $behind];
                break;
            case 'ahead':
                $partition = 0;
                $month = new DateTimeImmutable('first day of +3 months noon', new DateTimeZone('UTC'));
                $records[] = record(event($tenants[0], 'update', ['status' => 'active'], ['status' => 'suspended'], ['time' => $month->format('Y-m-d\TH:i:s\Z')]), 'dead:retries-exhausted', 5, true);
                break;
            case 'ordered':
                $partition = 0;
                for ($index = 0; $index < (int) ($argv[4] ?? 1); ++$index) {
                    $records[] = record(event($tenants[$index % 2], 'update', ['status' => 'active'], ['status' => 'suspended']));
                }
                break;
            default:
                fail("Unknown kind of batch $kind.");
        }
        $produced = produce($records, $partition);
        file_put_contents(getenv('STATE_DIR') . '/' . $name . '.json', json_encode($produced, JSON_THROW_ON_ERROR));
        printf("Produced %d records of the batch %s.\n", count($produced), $name);
        break;

    case 'entries':
        [, , $name, $seconds] = $argv + [3 => '60'];
        $events = to_record(batch($name));
        $ids = array_keys($events);
        $entries = [];
        wait_until((int) $seconds, static function () use ($ids, &$entries): bool {
            $entries = array_merge(...array_map(static fn(string $log): array => rows($log, 'source_event_id', $ids), LOGS));

            return count($entries) >= count($ids);
        }, sprintf('The %d events of %s were not all recorded within %d s.', count($ids), $name, $seconds));
        foreach ($events as $id => $record) {
            $event = $record['event'];
            $mine = array_values(array_filter($entries, static fn(array $entry): bool => $entry['source_event_id'] === Ulid::fromString($id)->toRfc4122()));
            if (1 !== count($mine)) {
                fail(sprintf('The event %s has %d entries, expected one.', $id, count($mine)));
            }
            $entry = $mine[0];
            $expected = [
                ...isset($event['tenant']) ? ['tenant_id' => Ulid::fromString($event['tenant'])->toRfc4122()] : [],
                'occurred_utc' => new DateTimeImmutable($event['time'])->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'),
                'actor' => $event['actor'],
                'on_behalf_of' => $event['onbehalfof'] ?? null,
                'action' => $event['data']['action'],
                'resource_type' => $event['data']['resourceType'],
                'resource_id' => $event['data']['resourceId'],
                'before_values' => values($event['data']['before']),
                'after_values' => values($event['data']['after']),
                'trace_id' => substr($event['traceparent'], 3, 32),
            ];
            if (isset($event['tenant']) !== array_key_exists('tenant_id', $entry)) {
                fail(sprintf('The entry of %s is in the log of %s.', $id, isset($event['tenant']) ? 'the cell' : 'a tenant'));
            }
            $actual = array_intersect_key($entry, $expected);
            foreach (['before_values', 'after_values'] as $column) {
                $actual[$column] = null === $actual[$column] ? null : json_decode((string) $actual[$column], true, flags: JSON_THROW_ON_ERROR);
            }
            if ($actual != $expected) {
                fail(sprintf('The entry of %s is %s, expected %s.', $id, json_encode($actual), json_encode($expected)));
            }
        }
        printf("Each of the %d events of %s is one entry of its tenant or of the cell, with its values and the trace id of its request.\n", count($events), $name);
        break;

    case 'ordered':
        $name = $argv[2] ?? fail('Usage: check.php ordered <batch>');
        $records = batch($name);
        usort($records, static fn(array $one, array $other): int => [$one['partition'], $one['offset']] <=> [$other['partition'], $other['offset']]);
        $expected = array_map(static fn(array $record): string => Ulid::fromString($record['event']['id'])->toRfc4122(), $records);
        $recorded = array_column(rows('audit_entry', 'source_event_id', array_keys(to_record($records))), 'source_event_id');
        if ($recorded !== $expected) {
            fail(sprintf('The entries of %s were recorded in the order %s, expected %s.', $name, json_encode($recorded), json_encode($expected)));
        }
        printf("The %d entries of %s were recorded in the order of their offsets.\n", count($recorded), $name);
        break;

    case 'unrecorded':
        $name = $argv[2] ?? fail('Usage: check.php unrecorded <batch>');
        $ids = array_values(array_filter(array_map(static fn(array $record): ?string => $record['event']['id'] ?? null, refused(batch($name))), is_string(...)));
        if ([] !== rows('audit_entry', 'source_event_id', $ids) || [] !== rows('cell_audit_entry', 'source_event_id', $ids) || [] !== rows('inbox', 'id', $ids)) {
            fail("A refused event of $name left an entry or an inbox row.");
        }
        printf("The %d refused events of %s left no entry and no inbox row.\n", count($ids), $name);
        break;

    case 'forget':
        $name = $argv[2] ?? fail('Usage: check.php forget <batch>');
        $ids = array_values(array_unique(array_map(static fn(array $record): string => Ulid::fromString($record['event']['id'])->toRfc4122(), batch($name))));
        $system = system_connection();
        try {
            $deleted = $system->createQueryBuilder()
                ->delete('inbox')
                ->where('id IN (:ids)')
                ->setParameter('ids', $ids, ArrayParameterType::STRING)
                ->executeStatement();
        } finally {
            $system->close();
        }
        if (count($ids) !== (int) $deleted) {
            fail(sprintf('The inbox held %d of the %d events of %s.', $deleted, count($ids), $name));
        }
        printf("The inbox forgot the %d events of %s.\n", $deleted, $name);
        break;

    case 'claimed':
        $name = $argv[2] ?? fail('Usage: check.php claimed <batch>');
        $events = to_record(batch($name));
        $rows = rows('inbox', 'id', array_keys($events));
        foreach ($events as $id => $record) {
            $mine = array_column(array_filter($rows, static fn(array $row): bool => $row['id'] === Ulid::fromString($id)->toRfc4122()), 'tenant_id');
            $tenant = Ulid::fromString($record['event']['tenant'])->toRfc4122();
            if ([$tenant] !== $mine) {
                fail(sprintf('The inbox holds the event %s in %s, expected once in %s.', $id, json_encode($mine), $tenant));
            }
        }
        printf("The inbox holds each of the %d events of %s once, in its tenant.\n", count($events), $name);
        break;

    case 'no-dead-letters':
        $name = $argv[2] ?? fail('Usage: check.php no-dead-letters <batch>');
        foreach (dead_letters(batch($name)) as $position => $letters) {
            if ([] !== $letters) {
                fail("The record at $position of $name is a dead letter.");
            }
        }
        printf("No record of %s is a dead letter.\n", $name);
        break;

    case 'dead-letters':
        $name = $argv[2] ?? fail('Usage: check.php dead-letters <batch>');
        $refused = refused(batch($name));
        $schema = EventSchema::read(CONTRACTS . '/dead-letter.headers.schema.json');
        $letters = dead_letters($refused);
        foreach ($refused as $record) {
            $position = $record['partition'] . '@' . $record['offset'];
            if (1 !== count($letters[$position])) {
                fail(sprintf('The dead-letter topic has %d records of %s, expected one.', count($letters[$position]), $position));
            }
            $letter = $letters[$position][0];
            $headers = $letter->headers ?? [];
            if ($letter->payload !== base64_decode((string) $record['value'], true) || $letter->key !== $record['key']) {
                fail("The dead letter of $position is not the original record.");
            }
            $expected = ['dlq-reason' => substr((string) $record['expect'], 5), 'dlq-group' => GROUP, 'dlq-attempts' => (string) $record['attempts']];
            if (array_intersect_key($headers, $expected) != $expected) {
                fail(sprintf('The dead letter of %s has the headers %s, expected %s.', $position, json_encode($headers), json_encode($expected)));
            }
            if ('dead:retries-exhausted' === $record['expect'] && !str_contains($headers['dlq-message'] ?? '', '23514')) {
                fail(sprintf('The dead letter of %s does not name the missing partition: %s', $position, $headers['dlq-message'] ?? ''));
            }
            if (!new Validator()->validate((object) $headers, $schema)->isValid()) {
                fail(sprintf('The headers of the dead letter of %s break the contract: %s', $position, json_encode($headers)));
            }
        }
        printf("The dead-letter topic holds each of the %d refused records of %s once, unchanged, with its headers.\n", count($refused), $name);
        break;

    case 'replayed':
        $name = $argv[2] ?? fail('Usage: check.php replayed <batch>');
        $replayed = array_values(array_filter(refused(batch($name)), static fn(array $record): bool => true === ($record['replay'] ?? false)));
        $copies = copies($replayed);
        foreach ($replayed as $record) {
            $position = $record['partition'] . '@' . $record['offset'];
            if (2 !== count($copies[$position])) {
                fail(sprintf('The topic holds %d records of %s, expected the original and its replay.', count($copies[$position]), $position));
            }
            $original = array_values(array_filter($copies[$position], static fn(Message $message): bool => $message->partition . '@' . $message->offset === $position));
            $replay = array_values(array_filter($copies[$position], static fn(Message $message): bool => $message->partition . '@' . $message->offset !== $position));
            if (1 !== count($original) || 1 !== count($replay)) {
                fail("The topic does not hold the original of $position besides its replay.");
            }
            $headers = static function (Message $message): array {
                $headers = $message->headers ?? [];
                ksort($headers);

                return $headers;
            };
            if ($replay[0]->key !== $original[0]->key || $headers($replay[0]) !== $headers($original[0])) {
                fail(sprintf('The replay of %s has the key %s and the headers %s, expected %s and %s.', $position, $replay[0]->key, json_encode($replay[0]->headers), $original[0]->key, json_encode($original[0]->headers)));
            }
        }
        printf("The topic holds each of the %d records of %s to replay twice, its replay with the key, value and headers of the original.\n", count($replayed), $name);
        break;

    case 'unreplayed':
        $name = $argv[2] ?? fail('Usage: check.php unreplayed <batch> [left]');
        $refused = refused(batch($name));
        if ('left' === ($argv[3] ?? null)) {
            $refused = array_values(array_filter($refused, static fn(array $record): bool => true !== ($record['replay'] ?? false)));
        }
        foreach (copies($refused) as $position => $copies) {
            if (1 !== count($copies)) {
                fail(sprintf('The topic holds %d records of %s, expected the original only.', count($copies), $position));
            }
        }
        printf("The topic holds each of the %d refused records of %s once; none was replayed.\n", count($refused), $name);
        break;

    case 'committed':
        [, , $name, $seconds] = $argv + [3 => '30'];
        $wanted = [];
        foreach (batch($name) as $record) {
            $wanted[$record['partition']] = max($wanted[$record['partition']] ?? 0, $record['offset'] + 1);
        }
        $offsets = [];
        wait_until((int) $seconds, static function () use ($wanted, &$offsets): bool {
            $offsets = committed(array_keys($wanted));
            foreach ($wanted as $partition => $offset) {
                if (($offsets[$partition] ?? -1) < $offset) {
                    return false;
                }
            }

            return true;
        }, sprintf('The group did not commit %s within %d s: %s.', json_encode($wanted), $seconds, json_encode($offsets)));
        printf("The group committed the offset after each record of %s.\n", $name);
        break;

    case 'uncommitted':
        [, , $name, $seconds] = $argv + [3 => '10'];
        $records = batch($name);
        $first = [];
        foreach ($records as $record) {
            $first[$record['partition']] = min($first[$record['partition']] ?? PHP_INT_MAX, $record['offset']);
        }
        $deadline = microtime(true) + (int) $seconds;
        do {
            foreach (committed(array_keys($first)) as $partition => $offset) {
                if ($offset > $first[$partition]) {
                    fail(sprintf('The group committed %d of partition %d, past the first record of %s at %d.', $offset, $partition, $name, $first[$partition]));
                }
            }
            usleep(500_000);
        } while (microtime(true) < $deadline);
        foreach (dead_letters($records) as $position => $letters) {
            if ([] !== $letters) {
                fail("The record at $position of $name is a dead letter.");
            }
        }
        printf("For %d s the group committed no record of %s and dead-lettered none.\n", $seconds, $name);
        break;

    case 'metrics':
        $expected = [
            'handled records' => static fn(): bool => [] !== array_filter(of_group('consumer.processed'), static fn(array $sample): bool => 'handled' === ($sample['labels']['outcome'] ?? null) && $sample['value'] > 0),
            'duplicate records' => static fn(): bool => [] !== array_filter(of_group('consumer.processed'), static fn(array $sample): bool => 'duplicate' === ($sample['labels']['outcome'] ?? null) && $sample['value'] > 0),
            'retried attempts' => static fn(): bool => [] !== of_group('consumer.retried'),
            'dead letters of every reason of the check' => static function (): bool {
                $reasons = array_map(static fn(array $sample): string => $sample['labels']['reason'] ?? '', of_group('consumer.dead_lettered'));

                return [] === array_diff(['retries-exhausted', 'schema-invalid', 'undecodable'], $reasons);
            },
            'lag' => static fn(): bool => [] !== of_group('consumer.lag'),
        ];
        foreach ($expected as $what => $found) {
            wait_until(30, $found, "VictoriaMetrics shows no $what of the group " . GROUP . '.');
        }
        echo 'VictoriaMetrics shows the handled, duplicate, retried and dead-lettered records and the lag of the group ' . GROUP . ".\n";
        break;

    case 'replay-metrics':
        $expected = ['dead_letters.replayed' => (float) ($argv[2] ?? 0), 'dead_letters.left' => (float) ($argv[3] ?? 0), 'dead_letters.waiting' => (float) ($argv[4] ?? 0)];
        $sums = [];
        wait_until(30, static function () use ($expected, &$sums): bool {
            foreach (array_keys($expected) as $name) {
                $sums[$name] = array_sum(array_map(static fn(array $sample): float => $sample['value'], array_filter(
                    metric('increase_pure((last_over_time({__name__="' . $name . '"}[95m]) default 0)[1h:15s])'),
                    static fn(array $sample): bool => REPLAY_GROUP === ($sample['labels']['messaging.consumer.group.name'] ?? null) && TOPIC === ($sample['labels']['messaging.destination.name'] ?? null),
                )));
            }

            return $sums === $expected;
        }, sprintf('VictoriaMetrics sums the dead letters of the group %s to %s, expected %s.', REPLAY_GROUP, json_encode($sums), json_encode($expected)));
        printf("VictoriaMetrics sums the runs of the group %s to %s.\n", REPLAY_GROUP, json_encode($expected));
        break;

    default:
        fail("Unknown action $action.");
}
