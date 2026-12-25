# Tenant provisioning

A new tenant is `provisioning` until the workflow `tenant-provisioning` of `identity-worker` gave it its owner, its
default roles and their access in OpenFGA and activated it, a few seconds later. [Workflows](../conventions/workflows.md)
describes the pieces. Its workflow id is `tenant-provisioning/<tenant id>`; a further run adds a ULID.

| The tenant is | What happened | What to do |
|---|---|---|
| `provisioning` for minutes | The workflow has not started, or a step cannot reach OpenFGA or PostgreSQL and is tried again | [A tenant stays provisioning](#a-tenant-stays-provisioning) |
| `failed` | A step failed five times for another reason, or the run was cancelled, and the steps before were undone | [A provisioning failed](#a-provisioning-failed) |

Nobody enters such a tenant: its founder sees it marked in `web`, and the API of a tenant answers them, as an admin of its
organization, 409 `tenant-provisioning`, or 409 `tenant-provisioning-failed` once the provisioning failed. Anybody else gets
403 `tenant-access-revoked`, as for a tenant that does not exist.

## Recognise it

`identity-starter` reports two gauges from the rows of the tenants every 5 seconds, also while the worker is down:
`tenant.provisioning.age`, how many seconds ago the run began of the tenant that has been provisioning longest, and
`tenant.provisioning.failed`, the number of failed tenants. vmalert evaluates the rules of
[docker/vmalert/rules/workflow.yaml](../../docker/vmalert/rules/workflow.yaml):

| Alert | Fires when | Means |
|---|---|---|
| `TenantProvisioningSlow` | the age stays above 300 for a minute | [A tenant stays provisioning](#a-tenant-stays-provisioning) |
| `TenantProvisioningFailed` | a tenant is failed for a minute, until it is provisioned again | [A provisioning failed](#a-provisioning-failed) |

Without a starter neither gauge is reported, and while the starter does not reach PostgreSQL both keep their last value;
`WorkflowStarterMissing` of [Workflow starts](workflow-starts.md) fires then.

The run is one trace with the request that created the tenant, with a span for each attempt of a step. Find it in Grafana by
the `trace_id` of a log line of the tenant, or by the attribute `tenant_id`; the span of the run itself shows only once
the run ended.

## Find the tenants

```bash
echo "SELECT tenant_id, status, created_at, updated_at FROM tenant WHERE status IN ('provisioning', 'failed') ORDER BY created_at" | docker compose exec -T postgres psql -U postgres identity
```

The database shows an id as a UUID, while the workflow, the logs and the commands take the ULID. The Temporal UI at
`https://temporal.gm.localtest.me` and the CLI list the runs with their ULIDs:

```bash
docker compose --profile temporal run --rm temporal-cli workflow list --query "WorkflowType='tenant-provisioning' AND ExecutionStatus!='Completed'"
```

Temporal forgets a closed run after 7 days; the status of the tenant and its audit log stay.

## A tenant stays provisioning

1. No run in the list: the start waits. See [Workflow starts](workflow-starts.md).
2. A run is open: its history shows the step that is tried again. `StepUnavailable` means that the step could not reach
   its database or OpenFGA. The run goes on by itself, at most a minute after both answer again.
3. A run is open and no step is running: no worker polls the task queue. Start `identity-worker`.
4. A step `remove-default-roles`, `revoke-access` or `fail` is tried again: the run is being undone, which goes on until it
   succeeds, whatever the failure. Remove its cause.

Cancel a run that is not to wait any longer. It undoes its steps first, so OpenFGA has to answer, and leaves the tenant
`failed`:

```bash
docker compose --profile temporal run --rm temporal-cli workflow cancel --workflow-id tenant-provisioning/<tenant id>
```

Do not terminate a run: nothing undoes its steps, and the tenant stays `provisioning`. The same happens when Temporal lost
its data. Once no run provisions the tenant, let another one take it over, which continues with what is there:

```bash
docker compose exec identity php bin/console identity:tenant:provision <tenant id> --take-over
```

The steps that did their work, with their results, are in `activity_execution` by the id of the workflow and of its run, for
30 days. Deleting a row does not repeat a step; it only lets a late attempt of it look at the tenant again.

A run that goes on all the same changes nothing any more: the tenant holds the id of its run (`workflow_run`) and
refuses the steps of any other.

## A provisioning failed

The membership, the roles and the tuples of the tenant are gone, no event named it, and its row remains with the status
`failed`. The history names the step and the class of the exception only, since Temporal keeps it in clear text. The log of
the worker has the rest:

```bash
docker compose --profile temporal logs identity-worker | grep <tenant id>
```

Remove the cause, then provision the tenant again. The founder need not sign up again; the page that said
that the setup failed does not look again by itself, so they load it or the list of their tenants again:

```bash
docker compose exec identity php bin/console identity:tenant:provision <tenant id>
```

Without `--take-over` the command refuses a tenant in any other status. A user whose sign-up failed gets no second personal tenant by signing in
again, so this is their only way to one, unless the failed tenant is [deleted](tenant-lifecycle.md#delete), which removes the
personal organization too.
