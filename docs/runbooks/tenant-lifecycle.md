# Tenant lifecycle

The operator of the cell suspends a tenant, resumes it and deletes it, and an admin of its organization deletes it too. The
tenant is `suspended`, `active` or `deleting` as soon as the request is answered, and a workflow of `identity-worker` then changes the access of its users in OpenFGA, within seconds.
[Workflows](../conventions/workflows.md#a-workflow-that-nothing-undoes) describes the pieces, and
[Tenant provisioning](tenant-provisioning.md) how a tenant comes to be.

| The tenant is | Its users | Its rows and the audit log |
|---|---|---|
| `suspended` | Every request of the tenant is refused: 403 `tenant-suspended` for a member and for an admin of its organization, 403 `tenant-access-revoked` for anybody else. `audit`, which knows no members, answers 403 `tenant-access-revoked` to everybody | Stay as they are |
| `active` again | Have the access that the memberships, groups and roles grant | |
| `deleting` | Every request of the tenant is refused as for a suspended one, with 410 `tenant-deleting`, and with 403 `tenant-access-revoked` once the membership of the user is gone | Go within seconds, the audit log aside |

A member may leave a suspended tenant. Nobody can be invited to it, and nobody can accept an open
invitation, whose 7 days go on: one that expired meanwhile is sent again after the resumption.

## Suspend and resume

Both take an access token of the operator of the cell, whom OpenFGA knows as `operator` of the cell
([First cell operator](cell-bootstrap.md)), and the id of the tenant as a ULID. An admin of the organization cannot, so that
nobody lifts a suspension of their own tenant.

```bash
curl -fsS -X PUT -H "Authorization: Bearer $TOKEN" https://api.gm.localtest.me/identity/v1/cell/tenants/<tenant id>/suspension
```

```bash
curl -fsS -X DELETE -H "Authorization: Bearer $TOKEN" https://api.gm.localtest.me/identity/v1/cell/tenants/<tenant id>/suspension
```

Both answer 204, also when the tenant is suspended or active already. A tenant that is being set up, failed or is being
deleted is a 409 `tenant-status-transition-not-allowed`. The audit log of the tenant names the operator as the actor of the
change, and other services learn of it by `identity.tenant.suspended.v1` and `identity.tenant.resumed.v1` once the access
is changed.

`audit` has no source of the status, so between the answer and the end of the workflow the audit log of a suspended tenant
can still be read. An admin of the organization may read it for up to 10 s more, while OpenFGA caches the answer of an
earlier check.

## Delete

A deletion has no grace period and cannot be taken back once it is answered, but for a first step that fails. The request
names the tenant by its name, or it is a 422 `tenant-name-not-confirmed`.

- An admin of the organization deletes the tenant in `web`, *Settings*, *Delete the tenant*, or with
  `PUT /v1/organizations/<organization id>/tenants/<tenant id>/deletion`. An owner who is no admin of the organization cannot.
- The operator of the cell deletes any tenant, in whatever status, and reads its name and status before:

```bash
curl -fsS -H "Authorization: Bearer $TOKEN" https://api.gm.localtest.me/identity/v1/cell/tenants/<tenant id>
```

```bash
curl -fsS -X PUT -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{"name": "<name>"}' https://api.gm.localtest.me/identity/v1/cell/tenants/<tenant id>/deletion
```

The answer is 202. The settings of a suspended tenant cannot be opened, so an admin of the organization deletes one through
the API. A tenant whose provisioning failed is deleted the same way.

Other services learn of the deletion by `identity.tenant.deleted.v1`, but for a tenant that was never active, of which they
never heard.

### What is left of a deleted tenant

| Where | What | Until |
|---|---|---|
| `audit`: `audit_entry` | Every entry of the tenant, those of its deletion and those that arrive later included | The retention drops their month |
| `audit`: `deleted_tenant` | That the tenant was deleted, and when | No entry is left, 30 days after the deletion at the earliest |
| `identity`: `inbox`, `activity_execution`, `workflow_start` | Ids of events and steps, without personal data | The next run of `identity:tenants:purge`, within an hour |
| `audit`: `inbox`, `activity_execution` | The same | 30 days |
| Kafka | Its events | The retention of the topics |
| Temporal | The histories of its runs, ids only | 7 days after they ended |
| Traces, logs and backups | Ids | Their own retention |

Nothing else of `identity` names the tenant, and no tuple does. With the last tenant of a personal organization the
organization goes too, so the next login of its user in a self sign-up cell signs them up again. Any other organization stays
without a tenant. The records of the users stay, since they belong to the cell.

The operator of the cell reads the audit log of a deleted tenant with the filters and cursors of the log of a tenant, and each
page is an entry of the log of the cell:

```bash
curl -fsS -H "Authorization: Bearer $TOKEN" https://api.gm.localtest.me/audit/v1/cell/deleted-tenants/<tenant id>/audit-entries
```

A tenant that is not deleted yet, or that was forgotten, is a 404 `deleted-tenant-not-found`.

### A deletion that failed

Before the first data is gone, a step that fails five times for another reason than an OpenFGA or PostgreSQL that does not
answer gives the tenant its earlier status and its access back, and the run fails. The same happens when the run is cancelled before
the first data goes. The tenant works again; the log of the worker names the cause. Remove it and delete the tenant again. A
tenant that was provisioning is `failed` then, and one that was just being suspended or resumed gets another run that
finishes this.

From the first removed data on nothing stops the deletion: a step that fails is tried again until it succeeds, and the tenant
stays `deleting` meanwhile.

## Recognise a run that is stuck

`identity-starter` reports the gauge `tenant.run.age` from the rows of the tenants every 5 seconds, also while the worker
is down: for each `temporal.workflow.type` how many seconds ago the run began that has been at work longest, 0 for none.
The alert `TenantRunSlow` of [docker/vmalert/rules/workflow.yaml](../../docker/vmalert/rules/workflow.yaml) fires when it
stays above 300 for a minute.

A suspended tenant refuses every request of `identity` whatever its run does. What a stuck suspension leaves open is the
audit log, and what a stuck resumption leaves is a tenant that is `active` and refuses its members with 403
`tenant-access-revoked`. A stuck deletion leaves a tenant that nobody can open, with a part of its data.

```bash
echo "SELECT tenant_id, status, workflow_run, run_started_at FROM tenant WHERE run_ended_at IS NULL ORDER BY run_started_at" | docker compose exec -T postgres psql -U postgres identity
```

```bash
docker compose --profile temporal run --rm temporal-cli workflow list --query "WorkflowType IN ('tenant-suspension', 'tenant-resumption', 'tenant-deletion') AND ExecutionStatus='Running'"
```

The workflow id is the type, the tenant and the run, each id as a ULID.

1. No run in the list: the start waits, see [Workflow starts](workflow-starts.md), or the run was terminated or lost, see
   the end of this list.
2. A run is open and no step is running: no worker polls the task queue. Start `identity-worker`, or
   `audit-worker` when the pending step is `audit-log.close`.
3. A step is tried again. `StepUnavailable` means that it could not reach its database or OpenFGA, `StepFailed` that it
   failed otherwise. It goes on by itself, at most a minute after the cause is gone. The log of the worker names it:

   ```bash
   docker compose --profile temporal logs identity-worker | grep <tenant id>
   ```

4. No run works on the tenant any more, because it was cancelled or terminated or Temporal lost its data: send the same
   request again. It starts another run in the place of the one that did not end. The alert goes on until one ends. A deletion goes on where the lost run stopped.
   Once the row of the tenant is gone the request is a 404, and only the last step may be missing, `remove-organization`: do
   not terminate a run there, or the personal organization stays and its user gets no other tenant by signing up.

Do not cancel a run to stop it: nothing undoes a suspension or a resumption but the other request, which takes the place of
the run at once, and a cancelled deletion goes on once it removed the first data.
