# Errors

How `web` shows a failed call of a service API, and its own failures. The `Error` module of `web` decides it in one
place, so the same failure looks the same on every screen. `/_components/errors`, in the dev and test environments
only and without login, shows every case over the in-memory demo API.

## The decision

`ApiClient` of `platform-api-client` throws an exception for every failed call, as the page API Conventions in
Confluence describes.
`ApiFailures` of `Error/Application/Query` decides how `web` presents it: by the problem type when a module
registered it, else by the status.

| The API answered | Presentation | Status of the error page |
|---|---|---|
| 422 | the errors of the form | 500 where there is no form |
| any other 4xx, such as 409, 412 or 400 | an error toast on the current page | 500 where the page does not stay |
| 429 | an error toast on the current page | 429 with its `Retry-After` where the page does not stay |
| 403 | an error page | 403 |
| 404 | an error page | 404 |
| 5xx, an error without a problem document, a success that is not a JSON object | an error page | 502 |
| nothing in time | an error page | 504 |
| nothing, the API was not reached, or the expired access token could not be refreshed for now | an error page | 503 |
| 401, or the provider refused to refresh the tokens (`LoginExpired`) | a new login, see below; when the login cannot start again, an error page | 500 |
| 403 `tenant-access-revoked` or `tenant-suspended`, 410 `tenant-deleting` | the landing page with a warning, see below | none |

`RestartLoginOnRefusedToken` handles a 401 before anything else: it ends the session and starts a new login, also
from a Turbo Frame or a Live Component, as [Turbo](turbo.md#an-expired-session) describes. A 401 that reaches
`ApiFailures` is one the restart left alone, a second refusal within a minute.

`LeaveRevokedTenant` of the `Tenancy` module handles the refusals of a tenant by an API next, 403 `tenant-access-revoked`,
403 `tenant-suspended` and 410 `tenant-deleting`: it forgets the tenant of the call, else that of the page, as the last-used
tenant, adds the warning `tenant.unavailable`, `tenant.suspended` or `tenant.deleting` of `tenancy` and redirects to the landing page with a 303, as `TenantAccessGate` does for a
tenant that is not one of the user's. A Live Component follows the redirect with a visit of the landing page; a
prefetch forgets nothing and adds no warning, unless it comes from a page of the same tenant, which Turbo shows on the
click. A Turbo Frame would get the landing page, which lacks the frame: no page
of `web` loads a frame that calls an API yet.

The permissions of the user in the tenant of a page, which only decide what the page shows, are the one call of a
page whose failure presents no error, as the calls of `EnterTenantOnLogin` are for a login: `RequestTenantPermissions` of the `Tenancy` module takes a 5xx, an error without a problem
document, a success that is not a list of permissions, no answer in time and an API that was not reached for no
permission, logs a warning and lets the page render without the entries and actions that need one. Any other refusal
of that call goes through the table above.

The text is the one the module registered for the problem type; an unknown type has the generic text of its
presentation: `validation.refused` of `common` for form errors, `toast.failed` of `error` for a toast, and the text
of the status for an error page, in the domain `error`. A page shows neither the `detail` of the problem, nor the URL
of the call, nor a stack trace. From 500 on, a page or toast of a traced request names its trace id as the reference a
user can quote: it is the `trace_id` of the line that logs the failure. Without a trace, as with
`OTEL_SDK_DISABLED`, there is no reference.

## Registering a problem type

A module that knows a problem type of an API gives it a text of its own, and optionally another presentation, with
a `ProblemTypes` of `Error/Application/Query` in its `Infrastructure`. Every implementation is collected without
configuration.

```php
final readonly class GardenProblemTypes implements ProblemTypes
{
    public function problemTypes(): iterable
    {
        yield new ProblemType('plant-name-taken', new TranslatableMessage('plant.name_taken', domain: 'garden'));
        yield new ProblemType('season-closed', new TranslatableMessage('season.closed', domain: 'garden'), Presentation::ErrorPage);
    }
}
```

- The type is the `type` member of the problem, the stable slug of the API.
- The text is a key of the module's own domain, written for the user.
- Without a presentation, the rule of the status applies: `plant-name-taken`, a 409, is a toast. `season-closed`
  shows as an error page, whose status follows the table above: 500 for a 409.
- A text that depends on the occurrence, such as the wait of a limit, is a closure that makes it of the `Problem`, which
  has the further members of the document (`extensions`) and the seconds of `Retry-After` (`retryAfter`):
  `new ProblemType('invitation-limit-reached', self::limit(...))` of `AccessProblemTypes`.
- A type belongs to one module. A type registered twice fails at the first failure that `web` presents.
- The types that a shared package answers in every service API belong to the `Error` module, in
  `PlatformProblemTypes`, with texts of `error`: `event-too-large`, a 422 of the outbox, `idempotency-key-reused`, a 422,
  and `version-stale`, a 412, show at the form, and `idempotency-key-in-progress`, a 409, and `too-many-requests`, a 429 that names the seconds to wait, as a toast.
  [Rate limits](rate-limits.md) describes the limits, those of `web` itself included, which show the same.
- `identity` answers the admins of an organization with types that no screen of `web` calls yet:
  `organization-last-admin`, a 409 for the last admin of an organization, and `organization-admin-not-found`, a 404. The
  module whose screen calls them registers their texts.
- The `Access` module registers the problems of the members, the groups and the roles of a tenant: `group-name-taken` and
  `role-name-taken` show at the form, `group-in-use`, `group-full`, `role-in-use`, `role-full` and `role-locked`, 409s, as
  a toast, and `group-not-found` and `role-not-found` as the 404 page. `membership-not-found`, `group-member-not-found`
  and `role-assignment-not-found`, 404s of what is gone meanwhile, are toasts too, as the action returns to a page that
  shows who is left, and so are the refusals of a removal and of a change of the owners, `tenant-last-owner`,
  `tenant-owners-full` and `already-owner`, 409s, `tenant-owner-not-found`, a 404, and `owner-removal-not-allowed` and
  `ownership-change-not-allowed`, 403s, on the page of the member. A user who leaves the tenant on its settings gets
  `tenant-last-owner` and `membership-not-found` as the same toasts there. The page of a member itself is the 404 page for a user who is none, which `MemberPages` answers.
- It registers the refusals of the invitations that a user manages, too: `invitation-already-open` and
  `invitee-already-member`, 409s, show at the form, and as a toast for a button of the list, as `AccessAction` shows
  every text that a module registered for a form; `invitation-closed`, a 409, `invitation-not-found`, a 404, and
  `invitation-limit-reached`, a 429, are toasts.
- The problems of a presented invitation, such as `invitation-expired`, and `already-member` are registered nowhere:
  `InvitationState` of the `Tenancy` module turns them into the states of the page `/invitation`, which keeps its own
  status, 410, 404 or 409.

## Where it shows

The presentation meets the request that the failure ends:

| Request | Form errors and toasts | Error page |
|---|---|---|
| A page, also a visit of Turbo Drive | the 500 page, since no page stays for a toast | the page with its status |
| A form submitted through `FormSubmission` | the errors of the form, or an error toast over the form, which keeps the entered values; 422 | the page, which Turbo shows in place of the form |
| Another submission of Turbo that takes a Turbo Stream | an error toast as a Turbo Stream, with the status of the API; the page stays | the page |
| A Turbo Frame | the 500 page, inside the frame | the page, inside the frame |
| A re-render or an action of a Live Component | an error toast as a Turbo Stream; the component keeps its state | an error toast with the text of the page, and the reference from 500 on |

- A page is inside the app shell when a user is signed in, and in a minimal layout otherwise. When the shell fails to
  render, the page shows in the minimal layout and a warning is logged; when that fails too, Symfony renders its own
  static page with the same status.
- Inside a Turbo Frame, `error/frame.html.twig` answers with the requested `<turbo-frame>` only, so the rest of the
  page stays.
- `assets/live_errors.js` renders the Turbo Stream that answers a failed Live Component request, in place of the error
  dialog of Live Components. Every error of a Live Component request is such a toast, also one of `web` itself; in
  development, an exception that is no HTTP exception shows Symfony's exception page in that dialog instead.
- A page carries `turbo-cache-control: no-cache`, so Turbo never shows it again from its cache.
- A form inside a Turbo Frame shows its toast when the answer to the frame includes `shell/_flashes.stream.html.twig`,
  as [Turbo](turbo.md#forms) asks.
- A request of Turbo or of a Live Component without a login is the 401 of [Turbo](turbo.md#an-expired-session), not an
  error page.

## The errors of web itself

The same pages answer the failures of `web`:

- An unknown URL is a 404. The last route, `error_not_found`, matches every URL that no other route does, so the
  firewall runs first: a signed-in user sees the page in the shell, and a visitor signs in first, as on every page that
  is not public. A method that the route of a path does not allow is a 404 too, not a 405.
- Access that `web` denies to a signed-in user is the 403 page.
- Any other exception is the 500 page. In development, where `error.exception_page` is on, an exception that is no
  HTTP exception shows Symfony's exception page instead; the test environment turns it off.

## Code

- Code does not catch the exceptions of `ApiClient`: it lets them through to the error handling, or uses the patterns
  that present them, `FormSubmission` and `DesignSystem:DataTable`.
- The PHPStan rule `platformApiClient.apiFailureCatch` of `platform-api-client`, which `web` includes from
  `extension.neon`, reports every `catch` that would catch an `ApiException`: by its class, or by a wider one such as
  `RuntimeException`, `Exception` or `Throwable`. A class or method that must catch one is a documented exception: it
  carries `#[HandlesApiFailures(reason: '…')]` with a constant reason. Today these are `ApiFormSubmission`, which
  presents a failure as `ApiFailures` decides, `StartSessionOnLogin` and `StoreTokensOnLogin`, which undo a login,
  `EnterTenantOnLogin`, which leaves a login on the landing page, `ErrorPageRenderer`, which falls back to a simpler
  page, `RequestTenantPermissions`, which takes a 5xx, a timeout or an answer it cannot read of the permissions of
  the tenant of a page for none, with a warning, so that the page renders without what needs one, and
  `HttpInvitationApi`, for which a token that admits the user no more is a state of the invitation page, `MemberPages`,
  for which a user who is no member is the page that does not exist, and `MyMembership`, for which a user whose
  membership ended after the page began has nothing to leave.
- `PresentApiFailures` turns a failure that nobody caught, also one that Twig wrapped, into a `PresentedApiFailure`
  with the status and the text to show. Symfony logs it: a 4xx at `warning`, from 500 on at `critical`, with the failure
  of the call as its previous exception. `ErrorPageRenderer`, which decorates Symfony's HTML error renderer, answers it.
