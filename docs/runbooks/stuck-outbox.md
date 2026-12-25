# Stuck outbox

The relay of a service publishes its outbox in the order of `position` and never skips a row, because a later version
of an aggregate must not overtake an earlier one. When the producer or the broker refuses a row, the relay retries it
about once a second, and no later row of the service is published, in any tenant. This runbook finds the cause, and
the row when one is at fault, and lists the ways out with what each means for the order of the aggregate.

[Event contracts](../conventions/events.md#publish-the-outbox) describes the relay. The workflows that commands ask for are
in another table with a process of its own, so a Temporal that is away never stops the outbox:
[Workflow starts](workflow-starts.md) handles them.

## Recognise it

The relay exports its gauges every 5 seconds to VictoriaMetrics, in development at `https://grafana.gm.localtest.me`
(Explore, data source VictoriaMetrics) with the `obs` profile:

- `outbox.lag` is the age in seconds of the oldest unpublished event. A relay that keeps up stays below a few seconds,
  because each batch takes the oldest rows. A stuck outbox keeps rising, in step with the clock.
- `outbox.unpublished` is the number of unpublished events. It rises with every command that emits.
- `outbox.leader` is 1 for the relay of a service that publishes and 0 for its followers.

vmalert evaluates the rules of [docker/vmalert/rules/outbox.yaml](../../docker/vmalert/rules/outbox.yaml), for each
service:

| Alert | Fires when | Means |
|---|---|---|
| `OutboxLagHigh` | the highest `outbox.lag` of the relays of the service stays above 60 for 5 minutes | Stuck, or a broker or the database that is away. The alert names the age of the oldest unpublished event |
| `OutboxLeaderMissing` | for a minute no relay of the service reports `outbox.leader` 1, while its relays reported in the past day | No relay publishes: none runs, or none reaches PostgreSQL |

Each relay process is a series of its own, labelled with its host and process: a container that restarts keeps its
series unless its process gets another id, a new container or pod starts another. VictoriaMetrics answers the last
sample of a series for 5 minutes after its relay stopped, so a query without a window still shows a killed leader as 1
and the last lag of a relay that was replaced. The rules read the samples of the last 30 seconds only, and so do these queries:

- `max by (service.name) (last_over_time({__name__="outbox.lag"}[30s]))`
- `sum by (service.name) (last_over_time({__name__="outbox.leader"}[30s]))`

While the database is away both alerts fire, since every relay reports 0 as leader and the rising lag of the backlog it
read last. A relay that alone cannot reach PostgreSQL reports that lag too while another relay drains the outbox, and
`OutboxLagHigh` fires for the service; its log names the loss. `OutboxLeaderMissing` knows a service from the relays
that reported in the past day: it never fires for a service whose relays never ran, and it clears a day after the last
relay of a service stopped.

VictoriaMetrics answers a query without the samples of the last 30 seconds, unless it passes `latency_offset=1ms`, and
vmalert reads 30 seconds back, so an alert follows the relays 30 to 45 seconds late. In development the alerts are in the
vmalert API, `docker compose exec vmalert wget -qO- http://127.0.0.1:8880/api/v1/alerts`, and in the series `ALERTS` of
VictoriaMetrics.

The log of the leading relay tells the cases apart. In development: `make logs service=<name>-relay follow=0 tail=50`.
The lines of librdkafka are in the channel `kafka`, with the `client` `relay` and their `facility` in the context, as
[the logs of librdkafka](../conventions/events.md#logs-of-librdkafka) describe; the others are in `app`.

| Log line | Level | What happened |
|---|---|---|
| `The Kafka producer refused an outbox event.` | error | librdkafka refused the record before sending it. The line names that record: its `position`, `event_id` and `topic`, and the exception its error. |
| `The broker confirmed <n> of <m> outbox events; the others stay unpublished.` | warning | The broker, or librdkafka after sending, refused records. The broker refuses a produce request of a partition as a whole, and its size limit applies to the batch, so a refusal does not single out a record. The line names the first refused record (`position`, `event_id`, `topic`, `error`) and the `topics` of all of them; the records librdkafka only purged afterwards (`Local: Purged in queue`) do not count. |
| `Fatal error: <error>: <reason>`, facility `FATAL` | emergency | Comes with a refused batch: the gapless guarantee stops the producer rather than let a later record through. The relay starts a new one. Read the warning line about the batch. |
| `<broker>: Connect to … failed: …` or `<broker>: Failed to resolve …`, facility `FAIL` | error | The broker cannot be reached. Nothing is refused: the relay waits and publishes everything once the broker is back. No row is stuck. librdkafka repeats an identical line at most every 30 s; `<broker>: Disconnected …` comes first when a broker went away: `info`, or `warning` with requests in flight. |
| `The Kafka client relay reported Local: All broker connections are down: …` | warning | The producer reaches no broker at all. It comes with the `FAIL` lines. |
| `The outbox relay lost its database connection.` | error | The relay cannot reach PostgreSQL. It logs this once, with the cause, tries again every second and takes the lock as soon as it can. Meanwhile `outbox.leader` is 0 and `outbox.lag` rises from the backlog the relay read last. No row is stuck. |
| `The outbox relay has been without its database connection for <n> s.` | warning | Once a minute while PostgreSQL stays away, with the latest cause, which can differ from the first, such as a refused password once the database is back. |
| `The outbox relay reconnected to its database after <n> s.` | info | Once, when the relay reached its lock and read its backlog and its pending events again; `seconds` is how long it was away. |

A stuck outbox shows the same positions in an error or warning line about once a second, while `outbox.lag` rises. Each attempt is also a producer span `send <topic>` in the trace of the request that wrote the event, which ends with the error of the attempt; the `trace_id` of the event's request, such as that of its audit entry, finds them in Grafana.

## Find the row

Connect to the database of the service as its `system` role, the role of the relay, which sees the rows of every tenant.
In development: `make psql db=<name> role=system`. `payload` holds the JSON that the relay publishes, byte for byte, so
`octet_length(payload::text)` is the size of the record's value. The record adds the key, the headers and its framing,
fewer than `KafkaPublisher::RECORD_HEADROOM` (1024) bytes.

Which row blocks depends on the log line:

- **The error line.** The row of its `position`. It is the unpublished row with the lowest position:

  ```sql
  SELECT position, id, tenant_id, type, topic, aggregateid, aggregate_version,
         octet_length(payload::text) AS bytes, created_at
  FROM outbox WHERE published_at IS NULL ORDER BY position LIMIT 1;
  ```

- **The warning line.** No row is at fault: the topic or the cluster refuses what the relay sends, a batch at a time,
  however small its records. The row of its `position` is where the relay goes on once the cause is fixed.

The later versions of the same aggregate, which must wait for it:

```sql
SELECT position, aggregate_version, type FROM outbox
WHERE published_at IS NULL AND aggregateid = '<aggregateid>' AND tenant_id IS NOT DISTINCT FROM '<tenant_id>'
ORDER BY position;
```

Use `NULL` for the tenant of a fact of the cell.

## Causes

| Error | Cause | Fix |
|---|---|---|
| `Broker: Message size too large` in the error line | The row is larger than the relay's producer takes, `platform_messaging.max_event_bytes` plus the headroom. The emitter refuses such an event, so the row was written under a higher limit, which was lowered before the outbox drained, before the limit existed, or by hand. | Set `max_event_bytes` of the service to at least `bytes` again and restart its relays; lower it once the outbox has drained. The setting goes up to 983040 bytes: only a change of the row, option 2 below, moves a longer one. |
| `Broker: Message size too large` in the warning line | The topic or the broker takes less than a batch of the relay's producer, which goes up to its `message.max.bytes`, `max_event_bytes` plus the headroom: `max.message.bytes` of the topic or `message.max.bytes` of the broker was set lower by hand. Several small records can exceed it together. The catalog never sets either, and the broker's default, 1048588 bytes, takes the largest batch the relay sends. | Remove the override of the topic with `kafka-configs.sh --bootstrap-server <brokers> --alter --entity-type topics --entity-name <topic> --delete-config max.message.bytes`, or raise the broker's setting, to at least `max_event_bytes` plus 1024. No change of a row helps. |
| `Local: Unknown topic` or `Broker: Unknown topic or partition` | The topic of the row does not exist: it is missing from the catalog, or the catalog was not applied. | Add the topic to `contracts/events/topics.csv` and apply it; in development `make topics`. |
| `Broker: Topic authorization failed`, `Broker: Cluster authorization failed` | The broker refuses the credentials of the relay. | Fix the ACLs or the `platform_messaging.relay.producer` settings of the service. |

A relay retries the row on its own. Only a changed setting of the relay needs a restart.

## The options and the order of the aggregate

1. **Fix the cause.** Change the setting, the topic or the broker, as the table says. The row and every later row are
   published in the order of their positions, and the order of each aggregate holds. Every consumer sees every
   version; the ones that waited arrive late. Take this way whenever there is one.
2. **Change the row by hand,** only when the cause is the row and cannot be fixed otherwise: a row the error line
   names that is longer than 983040 bytes, which no setting of the relay takes. A refusal of the broker is never one
   of them. This breaks the guarantees of the outbox, so it needs the owner's approval for that row. Run it as the `system` role in one transaction, and keep the row's `SELECT` output in the incident record. The
   payload holds identifiers only.
   - **Delete the row.** The event is lost: no consumer sees that version, and the next version of the aggregate
     arrives after a gap in `aggregateversion`. A consumer whose state depends on every version is wrong from then on
     and needs a repair of its own.
   - **Replace the payload** with a smaller one that still meets the contract of its type. Consumers see that version
     in order, but not the fact the command committed.

   Do not set `published_at` of the row: the relay deletes it as published, which loses the event as a delete does,
   and hides the step. A row that is published by hand after later versions breaks the order of its aggregate, and
   the inbox of a consumer does not restore it.

## Afterwards

`outbox.lag` falls to the age of the newest events and then below a few seconds, `outbox.unpublished` drains, and the
alerts clear within a minute. Tell
the owners of the consumers of the topic which event id, type and aggregate were affected, and what was done.
