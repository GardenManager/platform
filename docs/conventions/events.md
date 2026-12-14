# Event contracts

Run `make test-events` from the repository root. It needs Docker and Git, with no running broker. The check compares the working tree with the merge base of `origin/main` and `HEAD`. Use `make test-events base=<revision>` to choose another baseline. CI uses the target parent of the pull request merge commit and the previous tip on a push to main.

## Add an event

1. Name the type `<service>.<aggregate>.<fact>.v<N>`. Each name starts with a lowercase ASCII letter and continues with lowercase letters, digits or hyphens. Versions start at 1.
2. In [contracts/events](../../contracts/events/), copy the [sample schema](../../contracts/events/audit/audit.sample.recorded.v1.schema.json) and its [example](../../contracts/events/audit/audit.sample.recorded.v1.example.json) to `<service>/<type>.schema.json` and `<service>/<type>.example.json`. Set the type constant and declare the data fields. The schema validates the entire structured event through its reference to [the envelope](../../contracts/events/envelope.schema.json). A `$ref` stands alone: an object with a `$ref` has no other member anywhere in a schema file, also under `default`, `examples` or `$defs`. To constrain a referenced schema further, put both under `allOf`. Ajv in CI would apply keywords next to a `$ref`, while the PHP helper follows Draft 7 and ignores them.
3. Add a message to the matching channel of [asyncapi.json](../../contracts/events/asyncapi.json) with the type as its name, a relative reference to the schema and a Kafka UUID key. Channel addresses match [topics.csv](../../contracts/events/topics.csv). Add a new topic and its dead-letter topic to both files together. Once on `main`, a topic and its channel stay in both files, and an event version stays on its topic. To publish on another topic, add a new version there.
4. Test the producer output and give a validated example to the consumer. Run `make test-events` before opening the pull request.

The audit sample exists only for contract tests. No application publishes it. The audit dead-letter channel reserves the address until the consumer runtime defines the record format.

## Emit an event

The service template registers `PlatformMessagingBundle` alongside the CQRS, persistence and tenancy bundles. Inject `GardenManager\Platform\Messaging\Outbox\OutboxEmitter` into a command handler. Call `$outbox->emit($type, $aggregateId, $versionAfterChange, $data)` after changing the aggregate. Pass its ULID, positive version and an associative array of the event's data fields. A nested object is an associative array or a `stdClass`. Pass an empty one as `new stdClass()`, because `[]` encodes as a JSON list. The call returns the event ULID. A command handler must never call Kafka directly.

The command bus checks permissions and validation before opening its Doctrine transaction. Inside it, `CommandScope` supplies the command principal, including for a nested command. A request transaction alone cannot emit. The emitter takes the tenant from `TenantContext`, derives the source `urn:gm:<service>` and aggregate type from the event type, and stores the full structured event as JSONB on the same connection. The test environment checks the stored JSON with `EventContract` before insertion. Let an emission failure abort the command. The `qa` container turns the OpenTelemetry SDK off, so a kernel test of an endpoint that emits starts `RecordedSpans`. Without a span the emitter throws and the request fails.

Only a service principal can represent a user. Bind `RepresentedUser` to a trusted source that returns the represented user's UUIDv5 for that service. Without a binding or a represented user the attribute is absent. HTTP events use the main request's server span, even inside a Messenger dispatch. Other callers need an active span. A missing tenant or invalid trace prevents emission.

The outbox uses Debezium's `id`, `aggregatetype`, `aggregateid`, `type` and `payload` fields. The native UUIDs in `id` and `aggregateid` encode the event and aggregate ULIDs. The tenant policy protects each row, and the partial index orders unpublished rows by event id across tenants for the relay. The table has no ORM entity. The `app` role may insert and read rows but not update or delete them; only the relay's `system` role does. Keep the outbox migration when replacing the template's example module. Its tests use a table of their own, which `tests/bootstrap.php` creates.

Run `make test-new-service` to exercise commit, rollback, schema validation, tracing and tenant isolation on PostgreSQL in a generated service. Only test fixtures emit the sample.

## Structured JSON

The Kafka value is one [CloudEvents 1.0 JSON object](https://github.com/cloudevents/spec/blob/v1.0.2/cloudevents/formats/json-format.md). Use identifiers only. Keep personal details, credentials, invitation links and tokens out of every event, including examples.

| Attribute | Value |
|---|---|
| `specversion`, `type`, `source` | `1.0`, the versioned type and a non-empty URI reference for the source |
| `id`, `tenant` | Canonical uppercase ULIDs. Every event currently needs a tenant. The organization creation case needs a decision before its first producer ships. |
| `subject` | Aggregate ULID in lowercase UUID form, also the Kafka record key |
| `actor` | `user:<principal UUIDv5>` or `service:<name>`, as rendered by the CQRS principal |
| `onbehalfof` | Only for a service acting for a user. Use `user:<principal UUIDv5>`. Omit for a service acting alone. |
| `aggregateversion` | Positive CloudEvents integer after the change |
| `traceparent` | [W3C trace context](https://www.w3.org/TR/trace-context/) version 00, with nonzero trace and parent IDs. The relay must also carry trace context in Kafka headers. |
| `time`, `datacontenttype` | Optional RFC 3339 timestamp and optional `application/json` |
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

A producer must declare every emitted field. An older consumer projects `data` onto its known fields before validating and calling the handler. It still validates all required fields and the entire envelope. The helper is for tests and does not send records or commit offsets.

In the same version, add optional properties directly under `data.properties` or change schema descriptions. Keep the shared envelope and existing validation rules stable. For a breaking change, add a new version alongside the previous schema, example and AsyncAPI message. CI compares every existing schema with its counterpart, including optional fields and the common envelope. It also fails when a topic of the baseline leaves `topics.csv` or an event version leaves the channel address it had.
