# Repeated and concurrent writes

A client repeats a request when it got no answer, and two people change the same thing at the same time. Every service
API answers both the same way, through `packages/platform-api`: a `POST` carries an idempotency key and a `PATCH` the
version it was made on. A new service from the template has both. `PUT` and `DELETE` need neither, by the owner's
decision: repeating them creates nothing twice.

| Problem type | Status | When |
|---|---|---|
| `idempotency-key-missing` | 400 | A `POST` without `Idempotency-Key` |
| `idempotency-key-invalid` | 400 | A key that is not 1 to 255 visible ASCII characters |
| `idempotency-key-reused` | 422 | The key was used with another path, query or body |
| `idempotency-key-in-progress` | 409 | The first request with the key did not end within 3 seconds |
| `if-match-missing` | 428 | A `PATCH` without `If-Match`, or with `*`, which names no version |
| `version-stale` | 412 | The resource is another version than `If-Match` names |

## A key on every POST

- The client makes a new key for each new request, such as a UUID, and sends it again when it repeats the request.
- The first request with a key claims it for its principal, in its tenant or outside every tenant, in the table
  `idempotency_key` of the service and in the transaction of the request. It records its status, `Content-Type`,
  `Content-Location`, `Location`, `ETag` and body there. A request that fails leaves nothing, so its repetition runs.
- For 24 hours a repetition gets that answer again, with `Idempotency-Replayed: true`, and runs nothing.
- A repetition that arrives while the first request runs waits for it, at most 3 seconds
  (`platform_api.idempotency.lock_timeout`), and is `idempotency-key-in-progress` after that.
- `idempotency:purge` deletes the keys past their 24 hours as the `system` role. In development
  `<service>-idempotency-purge` runs it every hour, in a cell the CronJob `identity-idempotency-purge`, so a key and its
  answer are gone after about 25 hours.

### Exempt a POST

Every `POST` route needs a key, API Platform operation or controller, without a declaration of its own. One whose
repetition changes nothing, or whose answer must never be kept, is exempt by its route name with a reason:

```yaml
platform_api:
    routes_without_idempotency_key:
        preview_invitation: 'It changes nothing and is a POST only to keep the token out of the URL.'
```

An exempt route ignores the header. A route of `routes_without_transaction` cannot take a key and is exempt too.

### Personal data in a recorded answer

The answer is stored as it was sent, so a personal field in it outlives the resource by up to a day. When a command
erases such a field, it also erases it from the recorded answers, in the same transaction and with the row of the
resource locked: `RecordedAnswers::erase($id, 'email')` sets the field to null in every answer whose `id` is that
resource. The key stays used, so a repetition still runs nothing. `InvitationAnswers` of `identity` does so for the
address of a closed invitation.

The fingerprint of a request is the SHA-256 of its method, path, query and body, and stays until the purge.

## A version on every PATCH

- An answer with a resource that implements `Versioned` carries its version as a strong `ETag`, such as `"3"`. The
  client sends it back as `If-Match`.
- The HTTP server compresses an answer from 512 bytes on and then appends the encoding to the tag, `"3-gzip"`. A client
  sends back what it got; the service reads the version of both.
- The version counts the changes of what the `PATCH` can change and nothing else, so that a change elsewhere does not
  refuse it: a member who joins a group leaves the `ETag` of the group, and a suspension that of the tenant.
- The `ETag` guards a change. It validates no cache, and no service answers 304.

To add a `PATCH`:

1. Give the aggregate a counter that grows with each change, and put it into its view.
2. Let the resource implement `Versioned`, with the counter in a private property that
   `#[ApiProperty(readable: false, writable: false)]` keeps out of the body, and expose a `GET` of the same path.
3. Let the processor take `ExpectedVersion` and pass `get()` to the command as `expectedVersion`.
4. In the handler lock the row first, then compare:

```php
$group = $this->groups->findForUpdate($command->tenantId, $command->groupId) ?? throw GroupNotFound::withId($command->tenantId, $command->groupId);
VersionStale::unlessCurrent($command->expectedVersion, $group->revision());
```

Without the lock two changes of the same version both pass. A `PATCH` that succeeds although nothing read its
`ExpectedVersion` is a 500 and commits nothing.

## The checks

- `WriteRoutesTest` of a service fails for a `POST` that needs a key while `platform_api.idempotency` is off, for an
  exemption that names no `POST`, for a `PATCH` whose processor or controller takes no `ExpectedVersion`, and for a
  `PATCH` without a `GET` of its path that answers a `Versioned` resource.
- The OpenAPI document gets the headers and the [problems](problem-responses.md) from the same rules, so no operation
  declares them.
- `ConcurrentChangeTest` and `ConcurrentIdempotencyKeyTest` of `identity` send the requests at the same time.

## In web

A form that creates something has a hidden `idempotencyKey`, made when the form is rendered, and calls
`ApiClient::create()`. A form that changes something has the hidden field `SavedVersion::FIELD` with the `ETag` it was
rendered with, which `ApiClient::item()` reads and `ApiClient::change()` sends.
[Forms and tables](forms-and-tables.md#a-change-that-someone-else-made-meanwhile) describes what a 412 shows.
