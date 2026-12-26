# Audit of data changes

Every creation, change and deletion of the data of a tenant reaches the audit log of the tenant with its values before and after, and that of the data of the cell, which belongs to no tenant, the [log of the cell](#the-audit-log-of-the-cell). `packages/platform-audit` records each one in the transaction of its command as the event `audit.data.changed.v1`, or `audit.cell-data.changed.v1` for the cell, on `audit.events.v1`, through the outbox of the service, so an audit event exists exactly when the change was committed. The requests of a tenant that were denied and the permissions a command granted or revoked reach it the same way, as [denied requests and permission changes](#denied-requests-and-permission-changes), and the [reads](#classify-every-route) of its data by the classification of their route. `audit-consumer` of the `audit` service records each one as an entry of the audit log of its tenant in `audit_entry`, or of the cell in `cell_audit_entry`.

## Mark every entity

Every Doctrine entity of a service declares whether its changes are audited, with the attributes of `GardenManager\Platform\Audit\Attribute`, imported `as Audit`:

```php
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;

#[ORM\Entity]
#[ORM\Table(name: 'tenant')]
#[Audit\Audited('identity.tenant')]
final class Tenant
{
    private function __construct(
        // …
        #[ORM\Column(type: Types::STRING, length: 255)]
        #[Audit\Mask]
        private string $name,
        // …
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        #[Audit\Exclude]
        private DateTimeImmutable $updatedAt,
    ) {}
}

#[ORM\Entity]
#[ORM\Table(name: 'organization')]
#[Audit\Audited('identity.organization', cell: true)]
final class Organization {}
```

- `#[Audit\Audited('<service>.<resource>')]` names the resource type, such as `identity.tenant`: lowercase letters, digits and hyphens on both sides of the dot. `#[Audit\NotAudited(reason: '…')]` says why an entity is not audited.
- The PHPStan rule `platformAudit.entityAudit` of `packages/platform-audit/extension.neon`, which every service and the template include, refuses an entity that declares neither or both, a blank reason, a resource type of another form, `#[Audit\Exclude]` or `#[Audit\Mask]` outside an audited entity or both on one property, and a property of an audited entity whose name contains `mail` without one of them.
- An audited entity of a tenant maps its tenant to the column `tenant_id`, as a field or an owning to-one association, and has one identifier besides the tenant, or the tenant itself as its identifier, as the `tenant` of `identity` does. One of the cell, such as an organization or the record of a user, declares `cell: true` and maps no tenant. An entity that declares the one and maps the other fails the flush, so a forgotten tenant never puts a change into the log of the cell.
- `#[Audit\Exclude]` leaves a property out of every audit event; a change of excluded properties alone records nothing. `#[Audit\Mask]` records `"[masked]"` in place of a value other than null, so the log shows that the property was set or changed, by whom and when, but not to what. Events carry identifiers: a person is referenced by the principal id, and a property that may hold personal data is masked or excluded. A sign-up names a tenant after the display name or the email of its user, so the name of a tenant is masked.
- Domain may use the attributes: `deptrac.base.php` allows `GardenManager\Platform\Audit\Attribute` beside the tenancy attributes.

## What an audit event holds

| Where | What |
|---|---|
| `tenant`, `actor`, `onbehalfof`, `traceparent`, `time` | The envelope of the outbox: the tenant of the resource, the principal of the command, the user a service acted for, the trace of the request and the time of the change, which the schema requires |
| `data.action` | `create`, `update` or `delete` |
| `data.resourceType` | The resource type of the entity, `<service>.<resource>` |
| `data.resourceId` | The identifier of the resource in its lowercase RFC 4122 form, a ULID or a UUID |
| `data.before`, `data.after` | The values of the recorded fields by field: for a creation `{}` and every field after, for a change only the changed fields on both sides, for a deletion every field the entity was loaded with and `{}` after |
| `subject`, `aggregateversion` | A ULID of its own per event, neither the event id nor the resource, version 1; the subject is also the Kafka key |

- The fields are the mapped fields and owning to-one associations of the entity, but its identifier and its tenant, which `resourceId` and `tenant` carry. A to-many association is not recorded; an owning many-to-many association is excluded, or the flush fails.
- The tenant of an entity is the field or owning to-one association mapped to the column `tenant_id` alone, one of its identifier first. Every field and association mapped to `tenant_id` alone, such as an association to the root of the tenant beside a tenant field, is the tenant and not recorded.
- An association is recorded by the identifier of its entity, found as the resource of an audited entity is: the identifier besides the tenant of an entity keyed by its tenant and an id, such as a row of a tenant table, or the only identifier of any other entity, so an entity keyed by its tenant alone by that tenant. The names of the join columns of the association do not matter. Where the audit leaves out the tenant part of the key, which the envelope's `tenant` carries, it has to be the tenant of the audited entity, or the flush fails. The tenant of an entity whose key does not hold it is not checked. An association to an entity with more than one identifier besides its tenant fails the flush, even while it is empty; exclude it.
- An association between tenant tables that may be empty has join columns of its own, such as `tray_tenant_id` and `tray_id`, since Doctrine writes null to every join column of an empty association and so cannot share the `tenant_id` of its entity. Its foreign key is `MATCH FULL` and `CHECK (tray_tenant_id = tenant_id)` keeps the row it refers to in the tenant, as the rules of tenant tables in [`CLAUDE.md`](../../CLAUDE.md#code-conventions) say and `make test-rls` checks. The audit refuses an association to an entity of another tenant at the flush all the same, by the owner's decision, so the command fails with its message before the database refuses the row. It also refuses where the database would not: a required association that shares `tenant_id`, set to an entity of another tenant, writes that tenant into `tenant_id`, which row-level security refuses only to a role that does not bypass it.
- A ULID is in its canonical form, any other UID in its RFC 4122 form, a backed enum by its value, a `date` as `Y-m-d`, a `time` as `H:i:s`, any other point in time in RFC 3339 in UTC to the second, as the platform stores it. Any other object fails the flush; exclude or mask its property.
- A change compares the values before masking, so a masked field that changed is recorded, as `"[masked]"` on both sides.
- Each audit event is an aggregate of its own, because the outbox refuses a second event of one version of an aggregate, which the domain events of the same entity already use. The events of one resource therefore have no order between them on the topic; their `time` and their ids order them. The source is `urn:gm:audit`; the service that made the change is the first part of the resource type.

## When it is recorded

- `AuditListener` reads the creations, changes and deletions of the audited entities when a flush begins (`onFlush`) and records them once the flush has written them (`postFlush`), in the transaction of the command. A flush that fails records nothing, and a command that fails later rolls its audit events back with its changes.
- `FlushInCommand`, a middleware of `command.bus` right after `CommandScope`, flushes the entity manager when the handler returns, so that the changes are recorded in the scope of their command; a handler need not flush. The flush of `doctrine_transaction` comes after `CommandScope` and finds nothing left. A handler that dispatches another command flushes its own changes first, or they are recorded as those of the other command.
- A change of an entity of the cell is recorded outside every tenant only: a flush of one inside a tenant fails.
- A flush outside a command that changes an audited entity fails, since the outbox needs the command, its principal and a trace. A test that changes audited entities without a command, such as the test of a repository or a fixture, runs them through `CommandFlush::run()` of `GardenManager\Platform\Audit\Testing`, inside the transaction it began: it flushes in the scope of a command of the service `test`, or of the principal it is given, under a span of its own when none is active.
- An audit event longer than `platform_messaging.max_event_bytes` fails its command with `EventTooLarge`, as any event does, so no change commits without its audit event.

## Record a change without the entity manager

A command handler that changes data without the entity manager records the change itself with `AuditEmitter`:

```php
$this->audit->updated($tenantId, 'garden.sensor', $sensorId, ['reading' => 1], ['reading' => 2]);
```

`created()`, `updated()` and `deleted()` take the tenant, null for a resource of the cell, the resource type, the identifier and the values by field, in the forms above or as the objects they come from. `updated()` names the same fields before and after, at least one. The emitter refuses a resource type of another form and a field whose name contains `mail` with a value other than null or `AuditEmitter::MASKED`.

A repository that inserts the row of an audited entity itself, such as to survive the unique violation of a concurrent insert in a savepoint, calls `EntityAudit::created($entity)` once the row is in. It takes the resource type, the masks and the exclusions from the attributes of the entity, so no caller repeats them. The records of the users and the personal organizations of `identity` are recorded this way.

## Denied requests and permission changes

Two more audit events of a tenant share `audit.events.v1`: `audit.access.denied.v1`, a request that was denied, and `audit.permission.changed.v1`, a relation that a command granted or revoked. `AccessAuditEmitter` of `platform-audit` writes both through the outbox, each an aggregate of its own, version 1, with the principal of its command as the actor and the trace of the request. A denial on a tenant-less route and the grant or revocation of an organization admin belong to the cell and have [types of their own](#the-audit-log-of-the-cell).

| Type | `data` |
|---|---|
| `audit.access.denied.v1` | `permission`, the relation the principal lacks; `object`, `<type>:<ULID>` of the authorization model; `deniedBy`, `membership-gate`, `permission` or `voter`; `route`, the name of the route; `messageClass`, the command or query, for `permission` only |
| `audit.permission.changed.v1` | `change`, `grant` or `revoke`; `subject`, `user:<principal id>` or the users of an object that its tenant scopes, `<type>:<tenant ULID>/<ULID>#<relation>`, such as the assignees of a role, `role:<tenant ULID>/<role ULID>#assignee`; `relation`, such as `owner`; `object`, `<type>:<ULID>`, or `<type>:<tenant ULID>/<ULID>` for one that its tenant scopes, such as a group |

### Record a denied request

`DeniedAccessRecorder` of `platform-audit` listens to `kernel.exception` at priority 16, after the request transaction rolled back and before `ProblemDetailsListener` answers the problem, and records a main request that was denied, in the log of its tenant, or outside every tenant in that of the cell:

- by the membership gate: `TenantAccessRevoked` names the tenant and the permission the gate checked, `can_view_tenant`, on `tenant:<id>`, for the principal of the request;
- by the permission a command or a query declares: `PermissionDenied` names its principal, permission, object and message class;
- by a voter: an `AccessDeniedException` whose attributes are one permission and whose subject is an `ObjectReference`, as `denyAccessUnlessGranted()` and `#[IsGranted]` throw it; a denial of the firewall, whose subject is no object of the model, is not recorded.

The denied request made no change, so the recorder clears the entity manager, so that nothing the request left there commits with the record, and dispatches `RecordDeniedAccessCommand`, which needs no permission, as the denied principal in a `TenantTransaction::run()` of its own, inside the tenant of the request or outside every tenant. By the owner's decision a refusal of the gate reads nothing of the tenant and runs no statement but this one record. Failures of a check, the 503 and 500 of the checker, are no denials.

By the owner's decisions the audit log records up to 10 denials of a principal in a tenant, or outside every tenant, per minute (`DenialLimit::TENANT_LIMIT`) and up to 30 in all (`DenialLimit::PRINCIPAL_LIMIT`), so that a principal that tries many tenants, which need not exist, records no more. `DenialLimit` counts them in Valkey under `audit:denials:<principal>:<tenant>:<minute>`, with `cell` in place of the tenant outside every tenant, and `audit:denials:<principal>:<minute>`, through the `Redis` service of the application; the first denial over each limit logs a warning, and every denial counts in `audit.denials` by `outcome`: `recorded`, `suppressed` or `failed`. Without Valkey a denial is recorded with a warning. A denial that cannot be recorded logs an error and leaves the answer to the request as it is. In front of it Traefik limits [the requests of a client](rate-limits.md#at-the-edge), not the denials.

`web` records nothing: it holds no data, turns the membership gate off, and every call it makes meets the gate and the checks of an API, which record the denial.

### Record a permission change

A command that grants or revokes a relation of a tenant calls `granted()` or `revoked()` of `AccessAuditEmitter` in its transaction, with the tenant, the user or a `Userset`, the relation and the object, an `ObjectReference` or a `TenantObject`, so a command that rolls back records nothing:

```php
$this->audit->revoked($tenantId, Principal::user($userId), 'owner', new ObjectReference('tenant', $tenantId));
$this->audit->granted($tenantId, new Userset('role', $tenantId, $roleId, 'assignee'), 'can_manage_members', new ObjectReference('tenant', $tenantId));
$this->audit->granted($tenantId, Principal::user($userId), 'member', new TenantObject('group', $tenantId, $groupId));
```

`identity` calls it through `PermissionAudit` of its `Tenancy` module: `CreateTenantCommand` and `SignUpCommand` record the grant of the owner membership, and `MembershipRemoval` the revocation of the membership it removes, after it deleted the tuple. Its actor and its subject are the same user when a member left the tenant themselves. A member who becomes an owner gains `owner` on the tenant, and an owner who becomes a member loses it; neither writes an entry about `member`, since an owner is a member too, and the data change of the membership names both roles. A role gains and loses permissions the same way, one event each, for its assignees: when it is created, the default roles of a new tenant included, changed or deleted. A member who joins or leaves a group gains or loses `member` on the group, also when the group is deleted or the user stops being a member of the tenant; that entry is the only one of a member, and a change of the group itself is a data change. A member whom the group claim of their access token puts into a group, or takes out of it, has the same entries with `service:identity` as the actor, and one of the claim who is then added by hand another grant, by the user who added them. A role that is assigned to a member or a group is a grant of `assignee` on the role, `role:<tenant ULID>/<ULID>`, whose subject is the user or the members of the group, `group:<tenant ULID>/<ULID>#member`, and a revocation when it is taken back or the role, the group or the membership goes. A membership and a role are also audited as data, so a change of one writes both events, and the audit log of a new tenant starts with ten entries: the creation of the tenant, of its owner membership and of its two default roles, the grant of the owner and those of the five permissions of the default roles.

## The audit log of the cell

What belongs to no tenant has a log of its own, by the owner's decision for GM-124: the organizations and their admins, the records of the users, the bootstrap of the cell, the logins and logouts, the requests outside every tenant that were denied, and the reads of this log itself.

| Event of a tenant | Event of the cell |
|---|---|
| `audit.data.changed.v1` | `audit.cell-data.changed.v1` |
| `audit.access.denied.v1` | `audit.cell-access.denied.v1` |
| `audit.permission.changed.v1` | `audit.cell-permission.changed.v1` |
| `audit.resource.read.v1` | `audit.cell-resource.read.v1` |
| `audit.authentication.recorded.v1`, a switch of the tenant | `audit.cell-authentication.recorded.v1`, a login or a logout |

- By the owner's decision the events of the cell have types of their own, whose schemas forbid the tenant, so an event that lost its tenant fails its schema instead of landing in the log of the cell. They share `audit.events.v1` with the events of the tenants.
- The emitters of `platform-audit` take the tenant as null for the cell. The object of a relation of the cell may be the cell itself, `cell:<CELL_NAMESPACE>`, whose id is a UUID. The membership gate denies nothing outside a tenant, and a userset or an object that a tenant scopes is refused.
- `audit` keeps the entries in `cell_audit_entry`, which has the columns of `audit_entry` but the tenant, the same monthly partitions and the same retention. Its forced row-level security, `outside_every_tenant` on the table and on every partition, shows and takes a row only while `app.tenant_id` is empty, so no request of a tenant reads or writes one. The `app` and `system` roles only read and append.
- `GET /v1/cell/audit-entries` of `audit` answers a page of it, with the filters, the cursors and the problems of [the log of a tenant](#read-the-audit-log). It requires `can_view_audit_log` on `cell:<CELL_NAMESPACE>`, which only the [operator of the cell](../runbooks/cell-bootstrap.md) holds. Anyone else gets the 403 `permission-denied`, which is an entry of the cell itself, and so is every page the operator reads. `web` has no page for it.

What `identity` records in it:

| Resource type | Recorded |
|---|---|
| `identity.organization` | Its creation, the name masked, and the grants and revocations of `admin` on it, its first admin included |
| `identity.user` | The creation of the record of a user and each login or renewal that changed the name or the email, both masked, and each login and each logout as such; the resource is the principal id |
| `identity.cell-bootstrap` | Each bootstrap token issued, replaced and redeemed, the hash of the token masked |
| `identity.cell` | The grant of `operator` to the user who redeemed the token |

### Logins and logouts

`web`, which has no outbox, reports them to `identity` with the access token of the user, and `identity` writes `audit.cell-authentication.recorded.v1`, whose data are the action, `login` or `logout`, and the `userId`, and never a name, an email or a client address. The entry has that action and no values, the user as its actor and the trace of the request of `web`.

| Moment | Call | Entry | When the call fails |
|---|---|---|---|
| A completed login | `POST /v1/me/session`, the login hook | `login` | The login fails: `identity` stores the record of the user and the entry in one transaction |
| A refresh of the tokens | `PUT /v1/me/session` | None | A warning; the next refresh renews the record |
| A logout | `DELETE /v1/me/session` | `logout` | The logout stands without an entry, with a warning |
| The first request of the browser after the provider ended its session | `DELETE /v1/me/session` | `logout` | The same |

- By the owner's decisions for GM-157 the renewal has a route of its own, a login does not go on without its entry, and a user may report 30 logins a minute, as [Rate limits](rate-limits.md) lists.
- A login that starts again after an expired session is a login like any other. One whose answer from `identity` did not reach `web` in time leaves its entry although `web` undid the login.
- The event needs the trace of its request, as every event does, so nobody signs in while `identity` runs without the OpenTelemetry SDK.
- The provider ends a session without the browser, so `web` reports that logout when the browser comes back, with the access token it still holds, by the owner's decisions for GM-61 and GM-160. When the token expired by then, or the browser never comes back, there is no entry; `web` refreshes no token for it and logs a line at `notice` that names the principal. When the browser comes back with the callback of a new login, the logout is reported before that login; entries of the same second have no order in the log, so the two may still show the other way round.
- A service that calls one of the three gets the 403 `not-a-user` and leaves no such entry.
- Both are entries of the kind `authentication`, which the filter `kind` selects, and not of the kind `change`. Another action of that kind is a case of `AuditAction` whose `kind()` says so.

By the owner's decisions for GM-64 the log records authentication only from what `web` observes, so that it is the same with every provider, and no event of a provider is ingested. A [switch of the tenant](#switches-of-the-tenant) is an entry in the log of that tenant. A failed callback, which names no user, is no entry but a log line and the metric `login.failures`, see [Failed logins](../runbooks/cell-deployment.md#failed-logins). A wrong password never reaches `web`: only the log of the provider has it. [Authentication events](../versions.md#authentication-events) has the reasons.

The retention drops these entries too. Who operates the cell stays in `cell_bootstrap`.

## Switches of the tenant

A user who opens a page of another tenant than the one they used last leaves an entry in the log of the tenant they enter: the action `tenant-switch` of the kind `authentication` on the `identity.tenant`, with the user as the actor, the trace of the page and no values. Neither the event nor the entry names the tenant they came from, or a tenant would learn where else its user is a member.

1. `TenantAccessGate` of `web` lets the user into the page and makes the tenant the last-used one in Valkey. `LastUsedTenant::remember()` writes and reads the earlier value in one command, so of two requests at the same time one is the switch. An error of Valkey is none.
2. `ReportTenantSwitch` calls `POST /v1/tenants/{tenantId}/me/session` of `identity` once the response is sent. The page never waits for it.
3. `identity` lets the call past the membership gate and writes `audit.authentication.recorded.v1` of the tenant to its outbox, whose data are the action and the `userId`.

What counts, by the owner's decisions for GM-159:

- Every change of the last-used tenant, also from none: the first tenant of a user after a sign-up or an invitation, the first page after 30 days without one, and the page after a tenant that the user left or lost.
- Not a login that returns to the last-used tenant, a further page of the same tenant, or a page that a link outside the pages of that tenant prefetched, before the user opens a page of it.
- A page prefetched from an open page of the same tenant, as ADR-021 counts it as used: Turbo shows it on the click without another request. So with two tenants open in two tabs, a pointer that rests on a link in the one used earlier is a switch without a click.
- Each switch of a user who alternates between two tabs, up to 30 a minute, as [Rate limits](rate-limits.md) lists.

A switch has no entry when the report fails, is over the limit or gets no answer. The page is open all the same, `web` logs a warning and does not try again. A tenant that an API refuses while its first page renders was not entered and is not reported, and neither is one that the user leaves with that request.

The page of the audit log shows the switches on demand, as the reads: with *Switches to this tenant* or *Everything* under *Show*, or with the action.

## Classify every route

Every route says how the audit log treats its requests. A route that says nothing answers 500, and `RouteAuditTest` of its service, part of `make qa` and so of CI, fails with its name.

| `AuditClassification` | For | What happens |
|---|---|---|
| `SensitiveRead` | The data and the rights of other people, and the audit log itself | An outbox row in the transaction of the request, committed before the first byte of the answer; without it the answer is a 500 and no data |
| `StandardRead` | Every other read of a tenant | Sent to Kafka once the answer left, best effort; a lost one is counted |
| `Write` | A route that changes something | Nothing here: its command records the change |
| `NotAudited` | Anything else, with a reason | Nothing |

An API Platform operation names its classification in the extra property `audit`:

```php
new Get(
    uriTemplate: '/tenants/{tenantId}/members',
    // …
    extraProperties: [
        'problems' => [GroupNotFound::class],
        'audit' => new RouteAudit(AuditClassification::SensitiveRead, 'identity.user', filters: ['notInGroup', 'withoutRole']),
    ],
),
new Get(
    uriTemplate: '/tenants/{tenantId}/groups/{id}',
    // …
    extraProperties: ['audit' => new RouteAudit(AuditClassification::StandardRead, 'identity.group', id: 'id')],
),
new Post(
    uriTemplate: '/tenants/{tenantId}/groups',
    // …
    extraProperties: ['audit' => AuditClassification::Write],
),
```

- The resource type is that of what the answer shows, `<service>.<resource>`. A person is `identity.user`, by the principal id.
- `id` is the path variable of the one resource that is read. A list has none.
- `filters` are the query parameters whose values the audit log may show, such as an id or a state. The value of any other parameter is recorded as `"[masked]"`, so a new one that may hold a name or an email is safe without further thought.
- The resource class implements `ReportsRead`, whose `readIds()` gives the id of every resource in the answer.
- Any other controller has `#[RouteAudit(…)]` on its method or class, and one of a read reports before it returns, also when it returns a `StreamedResponse`: `new ReadReport($ids, $request->query->all())->reportFor($request)`. A read that reports nothing answers 500.
- A route takes a classification only when it fits: a `Write` takes no `GET`, a read takes only `GET` and `POST`, and a `StandardRead` is under the tenant prefix. A path that reads and writes is two routes.
- The routes of other bundles get their reason in `platform_api.route_audit`, by route name (`not_audited_routes`) or resource class (`not_audited_resources`). `web` gives one reason for all of its routes, by the owner's decision: it holds no data, and every read reaches an API, which records it.
- A sensitive read outside every tenant is recorded in the log of the cell. A standard read outside every tenant is refused, by `RouteAuditTest`: the user's own data, which `web` reads for every page, is `NotAudited` with that reason. A handler that finds the tenant itself, such as the preview of an invitation, whose route has no request transaction, records its sensitive read with `SensitiveReads::record()` inside its own transaction.

The routes today, by the owner's decision for GM-67:

| Classification | Routes |
|---|---|
| Sensitive | `…/members`, `…/members/{userId}`, `…/owners`, `…/invitations`, `…/invitations/{id}`, `…/groups/{groupId}/members`, `…/roles/{roleId}/assignees`, `POST /v1/me/preview-invitation` of `identity`; `…/audit-entries` and `/v1/cell/audit-entries` of `audit` |
| Standard | `/v1/tenants/{tenantId}`, `…/groups`, `…/groups/{id}`, `…/groups/{groupId}/roles`, `…/roles`, `…/roles/{id}` of `identity` |
| Not audited | `/v1/me`, `/v1/me/tenants`, `/v1/permissions`, `…/me/permissions` of `identity`; the health endpoints; every route of `web` |

### What a read records

`ReadRecorder` of `platform-audit` writes one `audit.resource.read.v1` per request with a successful answer, never one per resource, with the principal as the actor and the trace of the request:

| `data` | Value |
|---|---|
| `tier` | `sensitive` or `standard` |
| `route` | The name of the route |
| `resourceType`, `resourceId` | What was read; no `resourceId` for a list |
| `filter` | The path variables besides the tenant and the resource, and the query parameters besides `cursor` and `limit`, masked unless `filters` names them |
| `count`, `ids` | The number of resources in the answer and the ids of the first 100 of them (`AuditedRead::MAX_IDS`) |

- A refused or failed request reads nothing and records no read; a denied one is recorded as [a denial](#record-a-denied-request).
- The request transaction of a sensitive read is writable, by the owner's decision; that of every other GET stays read-only. The recorder clears the entity manager first, so a change that a read left there by mistake does not commit.
- A standard read is encoded with the answer and sent at `kernel.terminate`, when the client has its answer. `BestEffortPublisher` waits up to 100 ms for the broker (`platform_messaging.best_effort.flush_timeout`), by the owner's decision, which holds the worker thread, not the client; then the event leaves the queue of the producer, so nothing waits for the next request.
- `audit.standard_reads` counts the standard reads by `outcome`: `delivered` or `dropped`. A dropped event may have reached the topic all the same, when only the confirmation was late. The first event of a worker thread after a restart of the broker is dropped as a rule. A worker exports deltas, so a query counts them with `increase_pure((last_over_time({__name__="audit.standard_reads",outcome="dropped"}[95m]) default 0)[1h:15s])`.
- The stack without the profile `events` has no broker: every standard read is dropped and counted, and the sensitive ones wait in the outbox.
- The test environment sends nothing: `RecordedBestEffort` of `platform-messaging` keeps the standard reads. A test of a sensitive read records spans (`RecordsSpans`), as every test of an endpoint that emits.

`make test-identity-events` checks both tiers against a real broker, and stops it.

## Consume audit events

Deduplicate by the id of the event, not by its subject, a ULID of its own that matches neither the event id nor the resource. Every audit event has a time, and a tenant unless its type is one of the cell; in an audit event of a data change `before` and `after` are objects, empty for a creation and a deletion. The test environment of every service validates each audit event against its schema in [contracts/events/audit](../../contracts/events/audit) before the outbox takes it.

`audit-consumer`, the consumer of the group `audit.entries` in the `events` profile, reads `audit.events.v1` and records each audit event once:

- `DataChangedHandler` of the `AuditLog` module translates the event into `RecordAuditEntryCommand` on `command.bus`, as the service `audit`, with `#[NoPermissionRequired]`: the command that made the change checked its permission. Its handler appends an `AuditEntry`, which is `#[NotAudited]`, in the tenant transaction of the event, in which the inbox claims the event. Each handler takes the type of a tenant and that of the cell, and an event without a tenant becomes a `CellAuditEntry`.
- `AccessDeniedHandler` and `PermissionChangedHandler` record the other two types the same way, through `AuditEventEntries`, as the actions `access-denied`, `grant` and `revoke`. The resource of the entry is the object of the authorization model: its type is `<module>.<type>`, by the module of [contracts/authz](../../contracts/authz) that defines the type, so a denial on `tenant:<id>` names the resource `identity.tenant` that the data changes of the tenant name too, and a filter by the resource shows them together. `AuthorizationObject` holds the modules, and `AuthorizationObjectTest` fails when `model.json` defines a type it does not know. `ResourceReadHandler` records a read as the action `sensitive-read` or `read`, by its tier, with the resource type and id of the event, no id for a list, and its `route`, `filter`, `count` and `ids` as the values after. `AuthenticationHandler` records a login or logout as the action `login` or `logout` on the `identity.user`, without values. A denial keeps `permission`, `deniedBy`, `route` and `messageClass` as the values after; a grant keeps `subject` and `relation` as the values after, and a revocation as the values before.
- An entry holds the tenant, the actor and `onbehalfof` of the envelope, the action, the resource type and id, the values before and after, none for an empty side, the `time` of the event as `occurred_at`, the event id as `source_event_id` and the trace id of the `traceparent`, so that it leads to the trace of the request that made the change. Its own id is a new ULID.
- A delivery again finds the event in the inbox and records nothing. Once the inbox forgot the event, after 30 days, its entry is still there, and the event counts as processed before, by the owner's decision: `LogEntries::append()`, which the repositories of both logs use, inserts the entry with the query builder in a savepoint, and after a unique violation it looks up the entry of the source event in the same transaction. When it is there the command fails with `AuditEntryAlreadyRecorded`, which `AuditEventEntries` turns into `EventAlreadyProcessed` of `platform-messaging`: the inbox claims the event again, and the record is committed without a retry or a dead letter. PostgreSQL names the index of the partition in the violation, such as `audit_entry_2026_12_tenant_id_source_event_id_occurred_at_idx`, never the unique index of the log, `audit_entry_source_event` or `cell_audit_entry_source_event`, so the lookup tells the two apart; any other unique violation fails the attempts as before.
- An event of a month without its partition fails with SQLSTATE 23514 on every attempt and is dead-lettered after the fifth, with the SQLSTATE in `dlq-message`; [the replay](#replay-the-events-of-a-missing-partition) sends it back once the partition exists. While the database is unavailable the consumer retries in place and commits nothing.
- `consumer.processed` with the outcome `handled` of the group `audit.entries` counts the entries it recorded, `duplicate` the events the inbox held or whose entry was there, `consumer.dead_lettered` the dead letters and `consumer.lag` what waits; a log line tells the two kinds of duplicate apart. `make test-audit-consumer` checks it against a real broker and PostgreSQL.

## Read the audit log

`GET /v1/tenants/{tenantId}/audit-entries` of `audit`, at `https://api.gm.localtest.me/audit/v1/tenants/{tenantId}/audit-entries` through Traefik, answers a page of the audit log of the tenant of the URL to a caller with an access token who is a member of that tenant and holds the permission `can_view_audit_log` on it; the membership gate of the tenant resolver asks the first and `ListAuditEntriesQuery` declares the second. OpenFGA answers both checks in every environment: in development the owner of a tenant is its member and holds the permission through the tuples that `identity` writes, and the tests make their user a member (`TestUser::member()`) and grant the permission through a role of the tenant of their own (`TestUser::allow()`) in the store of the run. Without a token the answer is a 401 `unauthenticated` problem, for a caller who is no member, or a tenant that does not exist, a 403 `tenant-access-revoked`, and without the permission a 403 `permission-denied`.

```json
{
    "items": [
        {
            "id": "01KCF8Y6K2V4N9R7T5W3X1Z0AB",
            "occurredAt": "2026-12-15T10:30:15Z",
            "actor": "service:identity",
            "onBehalfOf": "user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a",
            "action": "update",
            "resourceType": "identity.tenant",
            "resourceId": "019b1a8a-5af2-5b89-e922-56e2f16de83f",
            "before": {"status": "active"},
            "after": {"status": "suspended"},
            "traceId": "4bf92f3577b34da6a3ce929d0e0e4736"
        }
    ],
    "next": "YTE3OTczMzA2MTUuMDFLQ0Y4WTZLMlY0TjlSN1Q1VzNYMVowQUI",
    "previous": null
}
```

- The entries come newest first by the time of the change, `occurredAt`, and within a second by their id; an event that arrived late or was replayed shows at the time of its change, not of its arrival. The time is RFC 3339 in UTC to the second, the resource id the RFC 4122 form of the audit event, an empty side of the values, before a creation or after a deletion, is `null`, and so is the resource id of a list that was read.
- Reading the log is a sensitive read, so every request for a page adds an entry of its own.
- The query parameters filter, and every filter given must match: `actor`, the principal who acted (`user:<principal id>` or `service:<name>`, not the user a service acted for), `action` (`create`, `update`, `delete`, `access-denied`, `grant`, `revoke`, `sensitive-read`, `read`, `tenant-switch`, which only the log of a tenant holds, and `login` and `logout`, which only the log of the cell holds), `kind` (`read` for the reads, `authentication` for the switches of the tenant, the logins and the logouts, `change` for every other entry), `resourceType` (`<service>.<resource>`), `resourceId`, a ULID or a UUID, `from`, the first instant, and `to`, the instant after the last, both RFC 3339 to the second with a zone, in the years 1 to 9999 in UTC, `to` after `from`. An empty value is invalid. `limit` is the size of a page, 1 to 100, 50 by default.
- `next` and `previous` are opaque cursors, `null` at the ends: send one back as `cursor` with the same filters and `limit`. A cursor holds the place of an entry, so following `next` lists every entry once while entries are appended; those appended newer than the first page show on a new first page.
- An invalid value is a 422 `validation-failed` problem whose violations name the parameter in `propertyPath`, a parameter the list does not take a 400 `bad-request`, a cursor the list did not give a 400 `cursor-invalid`, the problem of every list of a service API, `InvalidCursor` of `platform-api`.
- A time range, and the cursor of a page, bound `occurred_at`, so PostgreSQL reads only the partitions of those months; without a range the first page reads every partition. The indexes serve the time, the actor and the resource; `action` has none, so a filter on it alone reads the entries of the tenant in those partitions until the page is full, all of them when few match.
- [`contracts/openapi/audit.json`](../../contracts/openapi/audit.json) is the contract, which `OpenApiContractTest` of `audit` compares with the export and validates the answers of the API against.
- `web` shows the log of a tenant at `/t/{tenant}/audit-log`, in the sidebar of a tenant page for a user who holds `can_view_audit_log`, which `audit` checks again: the filters in the query of the page, 20 entries a page, without the reads and the [switches of the tenant](#switches-of-the-tenant) unless the filter *Show* or an action asks for them, by the owner's decisions, the changed fields of an entry and a link to its trace in Grafana. A filter that `audit` refuses shows at its field; a 403 `permission-denied` is the 403 page of the shell, and a 403 `tenant-access-revoked` returns to the landing page with a warning, as [Errors](errors.md#the-decision) describes. [Forms and tables](forms-and-tables.md#parameters-and-filters) describes the filters of a table.
- `VerticalSliceTest` of `tests/e2e` follows a new tenant from the forms of `web` through `identity`, its outbox, `identity-relay`, Kafka and `audit-consumer` to its entry on this page, and checks that the trace of the entry holds each of those steps; `make test-e2e` also requires it to fail on the missing entry while `audit-consumer` is stopped.

### The log of a deleted tenant

By the owner's decision for GM-94 a deleted tenant keeps its audit log until the retention drops it month by month, the entries of its deletion and those that arrive later included. Nothing deletes single entries, and no role gets the right to.

- The step `audit-log.close` of the workflow `tenant-deletion` records the tenant in `deleted_tenant` of `audit`. The workflow removes the row of the tenant in `identity` only after that.
- `GET /v1/cell/deleted-tenants/{id}/audit-entries` answers a page of the log to the operator of the cell (`can_view_audit_log` of `cell`), with the filters, the cursors and the problems of the log of a tenant. A tenant that is not in `deleted_tenant` is a 404 `deleted-tenant-not-found`, so the operator never reads the log of a tenant that is still there. Each read is a sensitive read in the log of the cell. `web` has no page for it.
- `audit:deleted-tenants:purge`, which `audit-purge` in `core` runs every hour, forgets a tenant once it has no entry left and its deletion is 30 days old, since an entry may still arrive from Kafka or a dead letter.
- The deletion records what it removes: the deletion of each role, group, membership and invitation, each revocation, and at last that of the tenant, all by `service:identity` for the user who asked for it. [Tenant lifecycle](../runbooks/tenant-lifecycle.md#what-is-left-of-a-deleted-tenant) lists what is left elsewhere.

## Keep the partitions

`audit_entry` and `cell_audit_entry` hold one partition per month in UTC and no DEFAULT partition, so an audit event of a month without its partition is refused. The console command `audit:partitions:maintain` of `audit` keeps a partition of each of the two for the current month, each of the next `AUDIT_PARTITIONS_AHEAD_MONTHS` months and every month between its oldest partition within the retention and the current month, and drops the partition of every month whose entries are all older than `AUDIT_RETENTION_MONTHS` months: a month goes once its end lies that many months in the past. A month before the oldest partition gets none, so a month that the retention dropped never comes back.

- It runs on the connection of `audit_owner`, the owner of the audit log, and refuses any other role, so that neither the `app` nor the `system` role ever creates or drops a partition. In Compose, `audit-partitions` in `core` runs it with the owner URL once the migrations are applied and then every hour; a Kubernetes CronJob takes its place in a cluster.
- Both settings are whole numbers: 1 to 24 months ahead, and a retention of at least 1 month. Neither has a default in the Symfony `.env` of `audit`; `.env.dist` gives the development values, 3 and 12. A missing or invalid one stops the command before it changes anything, with the reason on the standard error and in a log line at `error`. `--months-ahead` overrides the months ahead for one run; the retention comes from `AUDIT_RETENTION_MONTHS` only, so that no run drops more than the setting says.
- Each partition is created or dropped in a transaction of its own, which first takes a transaction-level advisory lock, so that two runs change the partitions one after the other, and waits at most 5 seconds for any lock, so that the reads and inserts of the audit log never wait long behind it. A partition comes from `audit_entry_create_partition(date)` or `cell_audit_entry_create_partition(date)` with the row-level security, the policy and the grants of its log. A second run changes nothing.
- The same transaction records the change in `audit_partition_change`, the local record of the partitions, which outlives the entries the retention drops: the action, the partition, its month, the retention a drop applied, the time and the trace id of the run. Only the owner writes it; the `app` and `system` roles may read it. A log line per change names the partition and the month.
- `--dry-run` lists the partitions it would create and drop and changes nothing.
- After every run it records `audit.partitions.ahead`, the months after the current one with a partition of both logs up to the first gap, and `audit.partitions.newest`, the first day of the newest month with one of both, in Unix time. vmalert of the `obs` profile fires `AuditPartitionMissing` when the next month has no partition and `AuditPartitionJobSilent` when no run reported for 3 hours and 10 minutes, from [docker/vmalert/rules/audit.yaml](../../docker/vmalert/rules/audit.yaml). [Audit partitions](../runbooks/audit-partitions.md) handles them. `make test-audit-partitions` checks the job, its metrics and both alerts.
- Dropping a partition removes its entries for good; the retention of production is to be agreed before production use.

## Replay the events of a missing partition

The events that `audit-consumer` dead-lettered because the audit log had no partition for their month go back to `audit.events.v1` by themselves once the partition job created the month, by the owner's decision. The console command `audit:dead-letters:replay` of `audit` runs the dead-letter replay of `platform-messaging` with `MissingPartitionSelector`:

- It reads `audit.events.v1.dlq` as the consumer group `audit.replay`, `platform_messaging.replay` of `audit`, up to the end each partition had when the run began, and reads the partitions of the audit log once per run, as the app role. It creates no partition.
- A dead letter of `audit.entries` whose reason is `retries-exhausted` and whose `dlq-message` names SQLSTATE 23514 and `no partition of relation "audit_entry"`, or `"cell_audit_entry"`, is decided by the partitions of that log and the month of the `time` of its event, with the settings of the partition job, `PartitionPolicy::admits()`: a month with a partition within the retention is replayed; a month that the job creates on its next run, the current one, one ahead or a missing one since the oldest partition, waits; a month past the retention, before the oldest partition or beyond the months ahead stays. Every other dead letter stays.
- A replayed event goes back with its value, key and headers without the `dlq-` ones, and the replay commits past it once the broker confirmed it, so `audit-consumer` records it once and a second run sends nothing; the inbox absorbs an event that a run sent but did not commit. A dead letter that waits stops its partition of the dead-letter topic uncommitted until the next run, which decides again.
- `audit-replay` of the `events` profile runs it once the migrations are applied and then every hour, and the CronJob `audit-replay` of a cell at minute 47 of every hour. The dead-letter topic keeps a record for 14 days, so an event whose month is not created within 14 days of its dead letter is lost.
- It prints what it did, logs each replayed dead letter at `notice` and each waiting one at `warning`, and counts them in `dead_letters.replayed`, `dead_letters.left` and `dead_letters.waiting` of the group `audit.replay`, with delta temporality, so the Collector adds the runs up in one series of each counter. Each audit event is an aggregate of its own, so a replayed one, which comes after later events, breaks no order. A missing or invalid setting stops it before it reads a dead letter. [Audit partitions](../runbooks/audit-partitions.md#replay-the-dead-letters-of-a-missing-month) has the runbook, and `make test-audit-consumer` checks it against a real broker.
