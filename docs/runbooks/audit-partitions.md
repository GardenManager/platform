# Audit partitions

The two audit logs of `audit`, `audit_entry` of the tenants and `cell_audit_entry` of the cell, hold one partition per
month in UTC and no DEFAULT partition, so an audit event of a month without its partition is refused with SQLSTATE 23514:
`audit-consumer` dead-letters it after five attempts. The partition job `audit:partitions:maintain` keeps for both the
partitions of the current month, the next months and every month
since its oldest partition, and drops those past the retention. The replay `audit:dead-letters:replay` sends the
dead-lettered events of a month back once the job created it. This runbook covers their alerts and running them by hand.

[Audit of data changes](../conventions/audit.md#keep-the-partitions) describes the job.

## Recognise it

The job records two gauges after every run, a dry run included, which reach VictoriaMetrics with the `obs` profile:

- `audit.partitions.ahead` is the number of months after the current one that have a partition of both logs, counted up to
  the first gap. It is the configured `AUDIT_PARTITIONS_AHEAD_MONTHS` after a successful run.
- `audit.partitions.newest` is the first day of the newest month that has a partition of both logs, in Unix time.

vmalert evaluates the rules of [docker/vmalert/rules/audit.yaml](../../docker/vmalert/rules/audit.yaml):

| Alert | Fires when | Means |
|---|---|---|
| `AuditPartitionMissing` | the last `audit.partitions.ahead` of the past 3 hours is below 1 | The next month has no partition. From its first second on, its audit events are dead-lettered |
| `AuditPartitionJobSilent` | no `audit.partitions.ahead` for 3 hours, and still none 10 minutes later | The job does not run, fails before it reports, or its metrics do not arrive |

In development the alerts are in the vmalert API, `docker compose exec vmalert wget -qO- http://127.0.0.1:8880/api/v1/alerts`,
and in the series `ALERTS` of VictoriaMetrics, which Explore of Grafana shows at `https://grafana.gm.localtest.me`.

## Find the cause

The job writes why it did not create the month to its standard error and as a log line at `error`:
`make logs service=audit-partitions follow=0 tail=50`.

| Log or output | Cause | Fix |
|---|---|---|
| `Failed to create audit_entry_<YYYY>_<MM>: … lock timeout`, or `cell_audit_entry_…` | A long transaction on that log held its lock for more than 5 seconds; creating or dropping a partition needs `ACCESS EXCLUSIVE` on the parent. | Run the job again. If it keeps failing, find the transaction with `SELECT pid, state, xact_start, query FROM pg_stat_activity WHERE datname = 'audit' ORDER BY xact_start` |
| `The partitions of the audit log are changed by its owner role only` | The job runs with another role than `audit_owner`. | Give it the owner URL, as `audit-migrate` has |
| `Set AUDIT_RETENTION_MONTHS.`, `Set AUDIT_PARTITIONS_AHEAD_MONTHS …` or `… must be a whole number of months …` | A setting is missing or invalid: the retention is at least 1 month, the months ahead 1 to 24. | Set it; the job changes nothing until it is valid |
| `The partition job waits until the migrations of audit are applied` | The migrations of `audit` are not applied. | `make migrate service=audit` |

## Run it by hand

The job runs as the owner role. In development its container is `audit-partitions`, which runs it at start and then
every hour:

```bash
docker compose exec audit-partitions php bin/console audit:partitions:maintain --dry-run
```

`--dry-run` lists what it would create and drop and changes nothing. Without it the job creates and drops, each partition
in a transaction of its own; it is idempotent, so a second run changes nothing. Besides the months ahead it creates every
missing month between its oldest partition within the retention and the current month, never one before it. `--months-ahead` overrides the months
ahead for one run. The retention comes from `AUDIT_RETENTION_MONTHS` only; to see what another retention would drop,
set it for a dry run:

```bash
docker compose exec -e AUDIT_RETENTION_MONTHS=24 audit-partitions php bin/console audit:partitions:maintain --dry-run
```

## Replay the dead letters of a missing month

The replay is automatic, by the owner's decision: `audit:dead-letters:replay` reads `audit.events.v1.dlq` as the
consumer group `audit.replay` and sends back to `audit.events.v1` each audit event that `audit-consumer` dead-lettered
with SQLSTATE 23514 because its month had no partition, with its value, key and headers without the `dlq-` ones, once
the month has a partition within the retention. `audit-consumer` then records it once; its inbox absorbs an event sent
back again. The replay runs as the app role and creates no partition. In development its container `audit-replay` of
the `events` profile runs it once the migrations are applied and then every hour; in a cell the CronJob `audit-replay`
runs it at minute 47 of every hour, after the partition job at minute 17.

For each dead letter of `audit.entries` it decides:

| Dead letter | What the replay does |
|---|---|
| SQLSTATE 23514, its month has a partition within the retention | Sends it back and commits past it |
| SQLSTATE 23514, the partition job creates its month on its next run: the current month, a month ahead, or a missing month since the oldest partition | Waits: stops reading its partition of the dead-letter topic without committing, so that its next run decides again |
| SQLSTATE 23514, its month is past the retention, before the oldest partition or beyond the months ahead | Leaves it in the dead-letter topic and commits past it |
| Any other reason or error | Leaves it in the dead-letter topic and commits past it |

So once the job runs again, the next run of the replay records the events of the missing month, a month that passed
without a partition included, because the job also creates the missing months since its oldest partition. A month past
the retention never gets a partition again, and its events stay dead letters.

The dead-letter topic keeps a record for 14 days: an event that waits longer, because the job stays broken, is lost.
`AuditPartitionMissing` fires a month before the first event of a missing month is dead-lettered, and
`AuditPartitionJobSilent` 3 hours after the job stopped reporting.

Each run prints what it did, such as `Replayed 2, left 0 and kept 0 waiting.`, logs each dead letter it sends back at
`notice` and each one that waits at `warning`, and counts them in `dead_letters.replayed`, `dead_letters.left` and
`dead_letters.waiting` of the group `audit.replay`. The Collector adds the runs up, and counts from zero again after 90
minutes without a dead letter, so this query gives the events sent back in a day:

```
increase_pure((last_over_time({__name__="dead_letters.replayed"}[95m]) default 0)[1d:1m])
```

Two cases hide a run from this query, while the lines that each run logs stay exact:

- 90 to 95 minutes passed since the run before that counted something. The hourly schedule keeps clear of that; a run by
  hand, or a schedule of 15, 30 or 45 minutes, may meet it.
- The Collector restarted between two runs. Its sum starts from zero without a gap, so only a sum smaller by an eighth or
  more shows the restart.

To run it at once after the job created a month:

```bash
docker compose exec audit-replay php bin/console audit:dead-letters:replay
```

In a cell, start a run of its CronJob:

```bash
kubectl --namespace <namespace> create job --from=cronjob/audit-replay audit-replay-now
```

A run that fails, such as when the broker does not confirm a record it sends back, exits with 1 and keeps what it
committed; the next run goes on from there. A run that stopped between a send and its commit sends that record again,
and the inbox absorbs it.

## Dropping is irreversible

A drop removes the partition and every entry of its month; neither a dry run nor the record of the drop can bring them
back. Each drop is recorded in `audit_partition_change` with the retention it applied:

```sql
SELECT occurred_at, action, partition_name, retention_months, trace_id FROM audit_partition_change ORDER BY id;
```
