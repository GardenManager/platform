# Event consumer

The consumer of a service reads its topics as a member of its group, one record at a time. A failed attempt is retried
in place while the member pauses every partition it holds, so no later record of those partitions overtakes it: a
transient failure, such as a database that is away, for as long as it takes, any other failure up to five attempts. A
record that the consumer cannot handle goes to the dead-letter topic `<topic>.dlq`, and the consumer goes on. This
runbook covers the alerts of a stalled group and of dead letters.

[Event contracts](../conventions/events.md#consume-events) describes the consumer.

## Recognise it

The consumer exports its metrics every 5 seconds to VictoriaMetrics, in development at `https://grafana.gm.localtest.me`
(Explore, data source VictoriaMetrics) with the `obs` profile, each with its group `messaging.consumer.group.name` and
its topic `messaging.destination.name`:

- `consumer.lag` is the number of records of a partition after the committed offset of the group, from the member that
  holds the partition. A member that reaches no broker reports none.
- `consumer.processed` counts the records processed, by `outcome`: `handled`, `duplicate` or `ignored`.
- `consumer.retried` counts the attempts after a failed one.
- `consumer.dead_lettered` counts the records sent to the dead-letter topic, by `reason`.

vmalert evaluates the rules of [docker/vmalert/rules/consumer.yaml](../../docker/vmalert/rules/consumer.yaml), for
each group of a service:

| Alert | Fires when | Means |
|---|---|---|
| `ConsumerStalled` | members of the group have records behind and processed none in the last minute, for 5 minutes | A member retries a record and holds its partitions. The alert names the records behind those members |
| `ConsumerDeadLettered` | the group sent a record to a dead-letter topic in the last 15 minutes, at once, for each topic and reason | The events of those records are not handled until someone replays them |

Each consumer process is a series of its own, labelled with its host and process, and VictoriaMetrics answers the last
sample of a series for 5 minutes after its consumer stopped, so `ConsumerStalled` reads the lag of the last 30 seconds
only. A group none of whose members runs, or reaches a broker, reports no lag and raises no alert. `ConsumerDeadLettered`
clears 15 minutes after the last dead letter of its topic and reason. When VictoriaMetrics received nothing of a
consumer for more than 20 minutes, as when the Collector or VictoriaMetrics was away, or `obs` started after `events` in
development, it fires again for 15 minutes for each topic and reason that the consumer dead-lettered since it started:
`dlq-time` of the dead letters tells whether they are new.

VictoriaMetrics answers a query without the samples of the last 30 seconds, unless it passes `latency_offset=1ms`, and
vmalert reads 30 seconds back, so an alert follows the consumers 30 to 45 seconds late. In development the alerts are in
the vmalert API, `docker compose exec vmalert wget -qO- http://127.0.0.1:8880/api/v1/alerts`, and in the series
`ALERTS` of VictoriaMetrics.

## A stalled group

The log of the consumer tells why its record waits. In development: `make logs service=<name>-consumer follow=0
tail=50`.

| Log line | Level | What happened |
|---|---|---|
| `The event consumer lost its database connection.` | error | The handler cannot reach PostgreSQL, a transient failure. The consumer logs this once, a reminder `The event consumer has been without its database connection for <n> s.` once a minute at `warning`, and `The event consumer reconnected to its database after <n> s.` at `info` when it is back, and handles the record then. |
| `The handler of <type> failed on attempt <n> of the event <event_id>; it runs again in <delay> ms.` | warning | Each failed attempt of any other failure. With `transient` true in the context it is retried for as long as it takes; the exception is the cause. |
| `The dead letter of the record at <position> failed; it is sent again in <delay> ms.` | error | The broker refuses the dead letter of a record, which waits until it is sent. |

Fix the cause the exception names: the database, or another service the handler calls. The member retries the record on
its own and processes the later ones once it went through; a restart of the consumer is not needed. A handler that marks
a failure transient that never passes, such as a bug, holds its partitions until a fix is deployed.

## Dead letters

The alert names the topic and the `reason` of the dead letters; the consumer logs each as `The record at <position> went
to the dead-letter topic: <reason>.` at `warning`, with the error and the attempts in the context.

| Reason | Means |
|---|---|
| `undecodable` | The value is no JSON object with a type: a producer that writes something else to the topic. |
| `schema-invalid` | The schema of the event's type in the consumer refuses the event: the producer and the consumer disagree on the contract. |
| `retries-exhausted` | The handler failed on every attempt. `audit-consumer` dead-letters an audit event of a month without a partition so, which [Audit partitions](audit-partitions.md#replay-the-dead-letters-of-a-missing-month) replays. |
| `unprocessable` | The handler refused the event with `UnprocessableEvent`. |

The dead-letter topic holds each record as it was, with the `dlq-` headers: `dlq-topic`, `dlq-partition` and
`dlq-offset` of the original record, `dlq-group`, `dlq-reason`, `dlq-error`, the first line of the message in
`dlq-message`, `dlq-attempts` and `dlq-time`. In development Kafbat UI shows them at `https://kafka.gm.localtest.me`,
topic `<topic>.dlq`. The topic keeps a record 14 days.

Fix the cause first: the producer, the contract or the handler. Then replay the record by producing its value, key and
headers without the `dlq-` ones to the topic of `dlq-topic`; the inbox of the consumer absorbs an event it handled
before. A replayed event arrives after the later events of its aggregate, so replay only events whose handler does not
depend on that order. Leave a record that no consumer should handle, such as an undecodable one, where it is.
