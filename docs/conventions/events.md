# Event contracts

Run `make test-events` from the repository root. It needs Docker and Git, with no running broker. The check compares the working tree with the merge base of `origin/main` and `HEAD`. Use `make test-events base=<revision>` to choose another baseline. CI uses the target parent of the pull request merge commit and the previous tip on a push to main.

## Add an event

1. Name the type `<service>.<aggregate>.<fact>.v<N>`. Each name starts with a lowercase ASCII letter and continues with lowercase letters, digits or hyphens. Versions start at 1.
2. In [contracts/events](../../contracts/events/), copy the [sample schema](../../contracts/events/audit/audit.sample.recorded.v1.schema.json) and its [example](../../contracts/events/audit/audit.sample.recorded.v1.example.json) to `<service>/<type>.schema.json` and `<service>/<type>.example.json`. Set the type constant and declare the data fields. The schema validates the entire structured event through its reference to [the envelope](../../contracts/events/envelope.schema.json). The envelope leaves the tenant optional, so the schema decides: an event of a tenant declares `"required": ["tenant"]` and `"tenant": { "$ref": "../envelope.schema.json#/definitions/ulid" }` among its properties, and a fact of the cell, which belongs to no tenant, `"tenant": false`, as [the creation of an organization](../../contracts/events/identity/identity.organization.created.v1.schema.json) does. Events carry identifiers only: the check refuses a field whose name contains `mail`, a `format` of `email` or `idn-email` and an email address in an example. A `$ref` stands alone: an object with a `$ref` has no other member anywhere in a schema file, also under `default`, `examples` or `$defs`. To constrain a referenced schema further, put both under `allOf`. Ajv in CI would apply keywords next to a `$ref`, while the PHP helper follows Draft 7 and ignores them.
3. Add a message to the matching channel of [asyncapi.json](../../contracts/events/asyncapi.json) with the type as its name, a relative reference to the schema and a Kafka UUID key. Channel addresses match [topics.csv](../../contracts/events/topics.csv). Add a new topic and its dead-letter topic `<topic>.dlq` to both files together; the dead-letter channel carries only `{ "$ref": "#/components/messages/deadLetter" }`. Once on `main`, a topic and its channel stay in both files, and an event version stays on its topic. To publish on another topic, add a new version there.
4. Test the producer output and give a validated example to the consumer. Run `make test-events` before opening the pull request.

The audit sample exists only for contract tests. No application publishes it. `audit.data.changed.v1`, the event of the [audit of data changes](audit.md), shares its topic `audit.events.v1`; every service writes it through `platform-audit`, not by hand.

## Emit an event

The service template registers `PlatformMessagingBundle` alongside the CQRS, persistence and tenancy bundles. Inject `GardenManager\Platform\Messaging\Outbox\OutboxEmitter` into a command handler. Call `$outbox->emit($type, $aggregateId, $versionAfterChange, $data)` after changing the aggregate. Pass its ULID, positive version and an associative array of the event's data fields. A nested object is an associative array or a `stdClass`. Pass an empty one as `new stdClass()`, because `[]` encodes as a JSON list. The call returns the event ULID. A command handler must never call Kafka directly.

The command bus checks permissions and validation before opening its Doctrine transaction. Inside it, `CommandScope` supplies the command principal, including for a nested command. A request transaction alone cannot emit. `emit()` takes the tenant from `TenantContext`. `emitIn($tenantId, …)` names it, for a command outside any tenant that creates the tenant, and `emitWithoutTenant(…)` writes a fact of the cell without one, from outside every tenant; inside a tenant both refuse any other tenant. The emitter derives the source `urn:gm:<service>` and aggregate type from the event type, looks up the topic of the type in [asyncapi.json](../../contracts/events/asyncapi.json), and stores the full structured event as its JSON text on the same connection: the `payload` column is `json`, not `jsonb`, so the relay publishes the bytes the emitter encoded and validated. A type that no channel of the catalog carries fails the command. The emitter reads the catalog when the container is built, so the images of a service contain `contracts/events`. The test environment checks the stored JSON with `EventContract` before insertion. Let an emission failure abort the command. The `qa` container turns the OpenTelemetry SDK off, so a kernel test of an endpoint that emits starts `RecordedSpans`. Without a span the emitter throws and the request fails.

An event is at most `platform_messaging.max_event_bytes` long in its JSON, 262144 bytes (256 KiB) by default, at least 1024 and at most 983040. A longer one fails the command with `EventTooLarge`, so nothing of the command commits, and an API answers it with the 422 problem `event-too-large`, which `web` shows at the form with a text of its own. Events carry identifiers only, so only a mistake, such as an unbounded list of ids, makes one that long. The relay derives the largest record of its producer from the same setting, so every event the emitter stores is one the relay can send; the broker and every topic of the catalog take more. Lower the setting only while no unpublished event of the service is longer: the relay would refuse that event and stop, as [Stuck outbox](../runbooks/stuck-outbox.md) describes.

Only a service principal can represent a user. Bind `RepresentedUser` to a trusted source that returns the represented user's UUIDv5 for that service. Without a binding or a represented user the attribute is absent. HTTP events use the main request's server span, even inside a Messenger dispatch. Other callers need an active span. A missing tenant or invalid trace prevents emission.

The outbox uses Debezium's `id`, `aggregatetype`, `aggregateid`, `type` and `payload` fields. The native UUIDs in `id` and `aggregateid` encode the event and aggregate ULIDs. `position` is an identity column that only the database assigns, at insert; `topic` holds the topic of the event. The tenant policy protects each row: it compares `tenant_id` with `IS NOT DISTINCT FROM`, so a fact of the cell, whose `tenant_id` is null, shows only outside every tenant, and the table is keyed by `id` under the exception `nullable-tenant` of the service's `config/tenant-schema.json`. Outside any tenant the outbox of the template takes only facts of the cell; a service whose commands create a tenant outside any tenant adds an `INSERT` policy for them, as `outbox_creation` of `identity` does. A partial index orders unpublished rows by position across tenants for the relay, and another finds the published rows it deletes. A unique constraint `NULLS NOT DISTINCT` on the tenant, the aggregate and its version refuses a second event of one aggregate version, so a command that wrote from a stale aggregate fails instead of publishing two events of one version. The table has no ORM entity. The `app` role may insert and read rows but not update or delete them; only the relay's `system` role does. Keep the outbox migration when replacing the template's example module. Its tests use a table of their own, which `tests/bootstrap.php` creates.

Run `make test-new-service` to exercise commit, rollback, schema validation, tracing and tenant isolation on PostgreSQL in a generated service. Only test fixtures emit the sample.

## Publish the outbox

The relay of each service, `bin/console outbox:relay`, publishes its outbox to Kafka. The service template runs it as `<name>-relay` in the `events` profile, with the `system` role in `DATABASE_SYSTEM_URL` and the brokers in `KAFKA_BROKERS`, and configures it with `platform_messaging.relay`. That system connection must reach PostgreSQL directly, without a pooler, because the relay holds its leader lock on it.

- **One leader.** Each relay of a service tries a PostgreSQL advisory lock; the one that holds it publishes, the others try again every second. A relay that is killed loses the lock with its session, so another one takes over within seconds.
- **Order.** The leader reads unpublished rows in the order of `position`, which the database assigns when the row is inserted, without a watermark: a row whose transaction commits after a later row was published is still read. Within an aggregate, a new version is written only after the previous one committed, so position order is version order, and the record key, the aggregate, keeps an aggregate on one partition.
- **Delivery.** The producer is idempotent with `acks=all` and the gapless guarantee, and it never times a record out locally. A row is marked published only after the broker confirmed it, then deleted. After a failed delivery the relay stops sending the batch, keeps the failed and the unsent rows and starts a new producer. While the broker is down nothing is marked and `outbox.lag` rises.
- **Records.** The value is the stored structured CloudEvent, byte for byte the JSON the emitter validated, the key the aggregate id in UUID form, and the headers carry `traceparent` and `content-type: application/cloudevents+json; charset=UTF-8`. The relay sets `message.max.bytes` of its producer to `max_event_bytes` plus `KafkaPublisher::RECORD_HEADROOM` (1024 bytes) for the key, the headers and the framing; `relay.producer` cannot set it, nor a `queue.buffering.max.kbytes` too small for such a record.
- **A refused event.** The relay never skips an event. When the producer or the broker refuses one, the relay retries it about once a second and publishes no later event of the service until it goes through, while `outbox.lag` rises. At every attempt it logs the position, id and topic of the event the producer refused, or of the first event of a batch the broker refused with the topics of the refusal; the broker refuses a batch as a whole, and its size limit applies to the batch. [Stuck outbox](../runbooks/stuck-outbox.md) finds the event and the cause, and lists the ways out.
- **Shutdown.** SIGTERM stops the sending, waits up to `shutdown_timeout` for the reports of what was sent, marks what the broker confirmed and releases the lock. The rest stays unpublished for the next leader. Give the container a longer stop grace period.
- **Duplicates.** When a relay dies after the broker confirmed a record and before it marked the row, the next leader publishes that record again. Consumers deduplicate by event id.
- **Traces.** Each send is a producer span `send <topic>` of the service of the relay, a child of the `traceparent` of its event, so it joins the trace of the request that wrote the event. It lasts from the send to the delivery report and carries the topic, the key and the event id; a failed report or a refusal ends it with its error, and a batch that ends before its report, such as on a failure of the database, with `No delivery report`. Each attempt of a stuck event is a span of its own. The record keeps the `traceparent` of the event, so the consumer span is its sibling under the same parent.

The relay exports the gauges `outbox.lag` (seconds since the oldest unpublished event was written), `outbox.unpublished` and `outbox.leader` over OTLP. An `outbox.lag` above 60 seconds for 5 minutes is a stuck outbox or a broker that is away, and no `outbox.leader` of 1 for a minute means that no relay of the service publishes; the [runbook](../runbooks/stuck-outbox.md#recognise-it) has the queries. Run `make test-relay` to check the relay against a real broker, PostgreSQL and VictoriaMetrics.

## Consume events

A service consumes with `bin/console events:consume`, which its `platform_messaging.consumer` configures: the `brokers`, the consumer `group`, named `<service>.<consumer>`, and the `topics` it reads. Run more containers of it to share the partitions of the topics; each processes one record at a time. The consumer needs `platform_persistence.system_connection`, through which it prunes the inbox.

A handler that changes data translates its event into a command and dispatches it on `command.bus`, as an API Platform processor translates a request, with the principal of its own service; the command declares its permission as any command does. `audit` records its entries this way:

```php
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;

#[AsEventHandler('audit.data.changed.v1')]
final readonly class DataChangedHandler implements EventHandler
{
    public function __construct(private CommandBus $commands) {}

    public function handle(ConsumedEvent $event): void
    {
        // $event->id, $event->tenantId, $event->aggregateId, $event->aggregateVersion, $event->actor,
        // $event->onBehalfOf, $event->traceparent, $event->time, $event->data
        $this->commands->dispatch(new RecordAuditEntryCommand(Principal::service('audit'), /* … */));
    }
}
```

The consumer of a service runs in a container of its own in the `events` profile, `<service>-consumer`, which extends the service, as `audit-consumer` does. `make up` applies the migrations after it starts the containers, so the container waits until `doctrine:migrations:up-to-date` passes before it runs `events:consume`: a missing table is no transient failure and would dead-letter the events.

- **Once per event.** The handler runs in the tenant transaction of the tenant of the event, on the tenant connection, so row-level security holds it to that tenant; a fact of the cell, which has no tenant, runs in a transaction outside every tenant, and `$event->tenantId` is null. The same transaction records the event id in the `inbox` table of the service template, without a tenant for a fact of the cell. A second delivery of the event finds it there and the handler does not run again. A handler that finds what its event does already done, as when the event comes again after the inbox forgot it, throws `EventAlreadyProcessed`: the processor catches it inside the transaction, so the inbox claims the event and the record is committed as a duplicate, without a retry or a dead letter. What the handler wrote before commits with the claim, so it throws before it writes, or after a savepoint undid its writes, as `audit` does for an entry that exists. A handler never reaches the system connection; the container refuses to build if one does.
- **Order.** The consumer commits the offset after a record only once its transaction committed. A failed attempt runs again in place, so no later record of its partition, and of its aggregate, overtakes it. Meanwhile the consumer pauses its partitions and keeps polling, which keeps it in its group however long the retries take.
- **Retries.** The pause doubles from `backoff` (1 s) up to `max_backoff` (30 s). A transient failure, of the database or one the handler marks with `TransientFailure`, runs again for as long as it takes. Any other failure runs again until the handler failed on `attempts` (5) attempts.
- **Dead letters.** A record that is no JSON object with a type, an event its schema refuses, an event whose handler failed on every attempt, and one the handler refuses with `UnprocessableEvent` go to `<topic>.dlq`. The value, the key and the headers of the record stay unchanged, and the consumer adds the `dlq-` headers of [dead-letter.headers.schema.json](../../contracts/events/dead-letter.headers.schema.json): the origin topic, partition and offset, the group, the reason, the error, the first line of its message and the attempts. The lines after it, where PostgreSQL puts the values of a row, stay in the logs. To replay a dead letter, produce its value, key and original headers to the topic in `dlq-topic`.
- **Replay.** `DeadLetterReplay` of `platform-messaging`, which `platform_messaging.replay` configures with a consumer group of its own and the brokers and settings of the consumer, does that for the dead letters that a `DeadLetterSelector` of the service picks. A run reads the dead-letter topics of the consumer's topics from the committed offsets of its group up to the end each partition had when it began, and offers the selector only a dead letter that the consumer's group wrote for the topic of its dead-letter topic. The selector replays it, leaves it, or lets it wait: a replayed one goes back with its value, key and headers without the `dlq-` ones and is committed once the broker confirms it; one left is committed; one that waits stops its partition uncommitted for the next run. A run that stops between a send and its commit sends the record again, which the inbox absorbs. A replayed event arrives after the later events of its aggregate, so a selector replays only events whose handler does not depend on that order. The counters `dead_letters.replayed`, `dead_letters.left` and `dead_letters.waiting` count the decisions by topic, with the group of the replay; a process that runs the replay once and exits exports them with delta temporality (`OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=delta`), and `sum_over_time()` totals its runs. `audit:dead-letters:replay` of `audit` is the first: [Audit of data changes](audit.md#replay-the-events-of-a-missing-partition).
- **Time.** `$event->time` is the `time` of the envelope, null where the schema of the type leaves it out; a type whose consumer needs it requires it, as `audit.data.changed.v1` does.
- **Types.** An event of a type without a handler is skipped. A handler takes the events of one type, which needs a schema in the contracts and a channel among the topics of the consumer. The consumer projects the data of an event onto the fields its own schema declares before it validates the event, as `EventContract::consume()` does, so it accepts the new optional fields of a newer producer.
- **Traces.** Each record is processed in a consumer span whose parent is the `traceparent` of its event, so the trace of a request continues in the consumers of its events, beside the producer span of the relay that sent it. Both carry the event id as `cloudevents.event_id`.
- **Shutdown.** SIGTERM finishes and commits the record in process, and the consumer leaves its group. A record that waits for another attempt stays uncommitted and comes again. Run the container with `init: true`.
- **Releasing a Kafka consumer.** Code that holds a `RdKafka\KafkaConsumer`, the event source and the replay included, releases its last reference to it, which closes the consumer and destroys it. It never calls `KafkaConsumer::close()`: ext-rdkafka 6.0.5 then never destroys the handle, whose threads run until PHP unloads the extension at the exit and crash the process there with status 139. `make stan` refuses the call in the apps, the packages and the tooling (`rdkafka.consumerClose`); the clients of the checks in `tests/`, which it does not analyse, follow the rule by hand.
- **Inbox retention.** The consumer deletes the inbox rows older than `inbox.retention` (30 days), a batch at a time.

The consumer exports the counters `consumer.processed` (by `outcome`: handled, duplicate, which the inbox held or the handler found processed before, or ignored), `consumer.retried` and `consumer.dead_lettered` (by `reason`), and the gauge `consumer.lag` of each partition, over OTLP, each with the group. Run `make test-consumer` to check it against a real broker, PostgreSQL, VictoriaMetrics and VictoriaTraces, and `make test-audit-consumer` for the consumer of `audit`.

## Structured JSON

The Kafka value is one [CloudEvents 1.0 JSON object](https://github.com/cloudevents/spec/blob/v1.0.2/cloudevents/formats/json-format.md). Use identifiers only. Keep personal details, credentials, invitation links and tokens out of every event, including examples.

| Attribute | Value |
|---|---|
| `specversion`, `type`, `source` | `1.0`, the versioned type and a non-empty URI reference for the source |
| `id`, `tenant` | Canonical uppercase ULIDs. The schema of the type requires the tenant, or forbids it for a fact of the cell, which belongs to no tenant. |
| `subject` | Aggregate ULID in lowercase UUID form, also the Kafka record key |
| `actor` | `user:<principal UUIDv5>` or `service:<name>`, as rendered by the CQRS principal |
| `onbehalfof` | Only for a service acting for a user. Use `user:<principal UUIDv5>`. Omit for a service acting alone. |
| `aggregateversion` | Positive CloudEvents integer after the change |
| `traceparent` | [W3C trace context](https://www.w3.org/TR/trace-context/) version 00, with nonzero trace and parent IDs. The relay also sends it as the `traceparent` header of the record. |
| `time`, `datacontenttype` | RFC 3339 timestamp, which the schema of a type may require, as `audit.data.changed.v1` does, and optional `application/json` |
| `data` | A closed JSON object defined by the event type. Declare `properties` explicitly, using `{}` when there are no fields. |

[CloudEvents context attribute names](https://github.com/cloudevents/spec/blob/v1.0.2/cloudevents/spec.md#attribute-naming-convention) accept only lowercase ASCII letters and digits. The project terms `on_behalf_of` and aggregate version therefore appear as `onbehalfof` and `aggregateversion`.

## Contract tests and evolution

The [EventContract helper](../../packages/platform-messaging/src/Testing/EventContract.php) takes the path to `contracts/events` and an expected type. It works with JSON decoded into PHP objects.

```php
use GardenManager\Platform\Messaging\Testing\EventContract;

$contract = new EventContract($directory, 'audit.sample.recorded.v1');
$contract->assertProduced(json_decode($emittedJson, flags: JSON_THROW_ON_ERROR));
$contract->consume($contract->example(), $handler);
```

A producer must declare every emitted field. An older consumer projects `data` onto its known fields before validating and calling the handler. It still validates all required fields and the entire envelope. The consumer runtime does the same with the same code, `EventSchema`. The helper is for tests and does not send records or commit offsets.

In the same version, add optional properties directly under `data.properties` or change schema descriptions. Keep the shared envelope and existing validation rules stable. For a breaking change, add a new version alongside the previous schema, example and AsyncAPI message. CI compares every existing schema with its counterpart, including optional fields and the common envelope. It also fails when a topic of the baseline leaves `topics.csv` or an event version leaves the channel address it had.

Until the catalog reaches 1.0.0, the owner allows breaking changes: a change that breaks these rules passes when it also raises `info.version` of [asyncapi.json](../../contracts/events/asyncapi.json), such as from 0.1.0 to 0.2.0. Every other check still runs. From 1.0.0 nothing breaks, and the version never goes down. `info.x-breaking-changes` states the rule in the catalog, and the check requires it; a baseline without it predates the rule.
