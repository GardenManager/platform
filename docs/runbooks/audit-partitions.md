# Audit partitions

`audit_entry` of `audit` holds one partition per month in UTC and no DEFAULT partition, so an audit event of a month
without its partition is refused with SQLSTATE 23514: `audit-consumer` dead-letters it after five attempts. The
partition job `audit:partitions:maintain` keeps the partitions of the current month and the next months and drops those
past the retention. This runbook covers its alerts and running it by hand.

[Audit of data changes](../conventions/audit.md#keep-the-partitions) describes the job.

## Recognise it

The job records two gauges after every run, a dry run included, which reach VictoriaMetrics with the `obs` profile:

- `audit.partitions.ahead` is the number of months after the current one that have a partition, counted up to the
  first gap. It is the configured `AUDIT_PARTITIONS_AHEAD_MONTHS` after a successful run.
- `audit.partitions.newest` is the first day of the newest month that has a partition, in Unix time.

vmalert evaluates the rules of [docker/vmalert/rules/audit.yaml](../../docker/vmalert/rules/audit.yaml):

| Alert | Fires when | Means |
|---|---|---|
| `AuditPartitionMissing` | the last `audit.partitions.ahead` of the past 3 hours is below 1 | The next month has no partition. From its first second on, its audit events are dead-lettered |
| `AuditPartitionJobSilent` | no `audit.partitions.ahead` for 3 hours, and still none 10 minutes later | The job does not run, fails before it reports, or its metrics do not arrive |

In development the alerts are in the vmalert API, `docker compose exec vmalert wget -qO- http://localhost:8880/api/v1/alerts`,
and in the series `ALERTS` of VictoriaMetrics, which Explore of Grafana shows at `https://grafana.gm.localtest.me`.

## Find the cause

The job writes why it did not create the month to its standard error and as a log line at `error`:
`make logs service=audit-partitions follow=0 tail=50`.

| Log or output | Cause | Fix |
|---|---|---|
| `Failed to create audit_entry_<YYYY>_<MM>: … lock timeout` | A long transaction on `audit_entry` held its lock for more than 5 seconds; creating or dropping a partition needs `ACCESS EXCLUSIVE` on the parent. | Run the job again. If it keeps failing, find the transaction with `SELECT pid, state, xact_start, query FROM pg_stat_activity WHERE datname = 'audit' ORDER BY xact_start` |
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
in a transaction of its own; it is idempotent, so a second run changes nothing. `--months-ahead` overrides the months
ahead for one run. The retention comes from `AUDIT_RETENTION_MONTHS` only; to see what another retention would drop,
set it for a dry run:

```bash
docker compose exec -e AUDIT_RETENTION_MONTHS=24 audit-partitions php bin/console audit:partitions:maintain --dry-run
```

## Replay the dead letters of a missing month

Once the partition exists, replay the dead letters of `audit.events.v1.dlq` whose `dlq-message` names SQLSTATE 23514 by
producing their value, key and original headers, without the `dlq-` ones, to `audit.events.v1`. The inbox of
`audit-consumer` absorbs an event that was recorded meanwhile.

## Dropping is irreversible

A drop removes the partition and every entry of its month; neither a dry run nor the record of the drop can bring them
back. Each drop is recorded in `audit_partition_change` with the retention it applied:

```sql
SELECT occurred_at, action, partition_name, retention_months, trace_id FROM audit_partition_change ORDER BY id;
```
