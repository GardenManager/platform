# Problem responses

The OpenAPI document of a service names every problem that each operation can answer, with its status, its type and
its headers. An operation lists only the problems of its module; the shared packages derive the rest.

## What the author writes

List the problems that the messages of the operation can fail with in its extra property `problems`:

```php
new Patch(
    uriTemplate: '/tenants/{tenantId}/groups/{id}',
    // …
    processor: ChangeGroupProcessor::class,
    extraProperties: ['problems' => [GroupNotFound::class, GroupNameTaken::class]],
    name: 'change_group',
),
```

- An entry is a class of `ProblemException`, whose type, title and status the document takes, or the status of an HTTP
  exception, such as `503` of the limit of the invitation emails in Valkey. The 429 of a limited route comes from its
  [rate limit](rate-limits.md). A 429 declares its `Retry-After`, which a class of its own gives with
  `retryAfter()`.
- A member that a client acts on, such as the id of the resource that stands in the way, is not only in the `detail`: the
  class answers it in `extensions()` and describes it in `extensionSchema()`, as `InvitationAlreadyOpen` of `identity`
  does with `invitationId`. The document then requires the member, and so does every test that provokes the problem.
- List what the handlers throw, also through an entity, a policy, a service or a query they ask, also when only rows and
  tuples that differ provoke it. Leave out what no request can provoke. A service may call every operation, so one that
  only a user can call declares `NotAUser`.
- A problem of another module comes from the message its handler asks, because the exceptions of a module are not part
  of its API: the message lists them in a constant, and the operation adds `...GetCurrentUserQuery::PROBLEMS`.
- An operation that enters a tenant outside the tenant prefix, as accepting an invitation does, adds
  `...TenantStatusGate::PROBLEMS`.
- Never document a response of 400 or more in `openapi`: the export refuses it.
- Run `make openapi` and commit the document.

## What is derived

| Problem | Status | From |
|---|---|---|
| `unauthenticated` | 401 | Every operation |
| `not-acceptable` | 406 | Every operation |
| `not-found` | 404 | A variable in the path, whose value has another form than the route takes |
| `bad-request`, `unsupported-media-type` | 400, 415 | A body that the operation reads |
| `validation-failed` | 422 | A constraint on a parameter, on the input or, with a body, on a message |
| `cursor-invalid` | 400 | A query parameter `cursor` |
| The problems of the keys and versions | | The rules of [Repeated and concurrent writes](writes.md) |
| `tenant-access-revoked`, `tenant-not-found`, `tenant-provisioning`, `tenant-provisioning-failed`, `tenant-suspended`, `tenant-deleting` | 403, 404, 409, 409, 403, 410 | A path under the tenant prefix |
| `permission-denied` | 403 | `#[RequiresPermission]` on a message |
| `service-unavailable` | 503 | A permission check, that of the membership gate included |

The messages of an operation are the commands and queries that its provider and its processor import. A provider or
processor that imports none stops the export.

A shared package that answers another problem adds a `ProblemSource` of `platform-api` with the tag
`ProblemSource::TAG`.

## What a client reads

- Each type is one schema, such as `GroupNotFoundProblem`, with its type, title and status as constants. Only
  `ValidationFailedProblem` has `violations`.
- A status with several problems is a `oneOf` with `type` as the discriminator. A status with one refers to the
  response of that name in `components.responses`.
- The `default` response stands for any other failure, a 500 included, and has the schema `Problem`. A 502 or 504 comes
  from the proxy and is no problem document.

## The checks

- `DeclaredProblemsTest` of a service fails for an operation that lacks a shared problem its path, body, parameters or
  headers call for, and for one without `permission-denied` that the test does not name in `WITHOUT_PERMISSION`. The
  document does not show what is validated, so a missing `validation-failed` shows only when a test provokes it.
- In the test environment `UndeclaredProblemListener` compares every problem that an operation answers with those it
  declares, and fails the test for any other. So a test that provokes a problem also proves that it is declared. It
  finds neither a problem that no test provokes nor one that is declared and never answered.
- `SharedProblemsTest` of `identity` provokes the shared problems and validates the answers against the document.
