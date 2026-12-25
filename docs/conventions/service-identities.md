# Service identities

A service acts under its own name when no user is there: a consumer, a scheduled job, or a call of another service.
Its principal is `service:<name>`, such as `service:audit`.

| Situation | What names the service |
|---|---|
| A command or query of its own process, such as in a consumer or a job | `Principal::service('<name>')`; it needs no access token |
| A request to the API of another service | The access token of its own OIDC client |

Every command and query that a service dispatches declares `#[RequiresPermission(...)]` or
`#[NoPermissionRequired(reason: '...')]`, as any other does.

## Accept the token of a service

`OIDC_SERVICE_CLIENTS` maps the clients of the services at the provider to their names,
`<client id>=<service name>`, separated by commas. Empty, the API accepts no service, and it refuses a token whose `azp`,
else `client_id`, is neither in this list nor in `OIDC_AUDIENCES`.

- `ConfiguredAccessTokenHandler` of `platform-security` takes a token for one of a service when its `azp`, else its
  `client_id`, is in that list. The user of the request is then an `ApiService`, and `CurrentPrincipal` gives
  `service:<name>`.
- The token must be a JWT, also in a cell whose user tokens are opaque (`OIDC_ACCESS_TOKEN_HANDLER=oidc_user_info`):
  OpenID Connect defines no userinfo of a client. Its signature, issuer and expiry are checked as those of a user
  token are, and its `aud` has to name a client of `OIDC_AUDIENCES` or of `OIDC_SERVICE_CLIENTS`.
- A client is in one of the two lists only, since its tokens name either users or a service.
- What only a user has, such as a user record or a tenant of their own, answers the 403 `not-a-user` problem
  (`NotAUser` of `platform-cqrs`). A handler gets it from `UserPrincipal::idOf()` or `PersonalPrincipal::idOf()` in
  `identity`, and its operation declares it.

## What a service may do

No service holds a relation in OpenFGA, because none needs one. So a service reaches only the operations whose message
declares `#[NoPermissionRequired]`:

- the membership gate refuses it in every tenant with `tenant-access-revoked`;
- a permission check denies it with `permission-denied`;
- the audit log records both, with the service as the actor.

The first service that needs more adds it in its own change: a relation of [the model](../../contracts/authz) that takes
`service`, who writes the tuple, the rule of the membership gate, and `AccessAuditEmitter` and its schemas, which take
only a user or the users of a role or group as the subject of a grant.

## Call another service

No service calls another one yet. The first one that does:

1. gets its client: `docker/authentik/blueprints/services.yaml` has one for `identity`, `audit` and `notification`, for
   the client credentials grant only, with a policy that refuses the app passwords of users;
2. reads `OIDC_SERVICE_CLIENT_ID`, `OIDC_SERVICE_CLIENT_SECRET` and `OIDC_SERVICE_AUDIENCE` in the container that calls,
   and in no other, the secret from `<NAME>_SERVICE_CLIENT_SECRET` of `.env`, and from a Secret in the chart;
3. turns the token source on and decorates the scoped client of the API with it:

```yaml
platform_security:
    service_client: true
```

```yaml
identity.client.bearer:
    class: GardenManager\Platform\ApiClient\Http\BearerTokenHttpClient
    decorates: identity.client
    arguments: ['@.inner', '@GardenManager\Platform\Security\ServiceToken\ServiceAccessTokens']
```

`OIDC_SERVICE_AUDIENCE` is the `audience` parameter of the token request, for a provider that leaves `aud` empty
otherwise, such as Ory Hydra. It is empty for Authentik, which always writes the client id.

`tests/conformance/service-call.php` is a kernel wired this way, which `make test-conformance` runs against both
providers.

### The access token

`ServiceAccessTokens` takes the token from the memory of the worker, else from Valkey, else from the provider.

- **Lifetime.** A token is replaced from 30 s before it expires, or from half of its lifetime when that is shorter.
- **One request.** One process at a time asks the provider, under a lock in Valkey. The others wait up to 6 s and use the
  token it got.
- **Valkey** holds the token until it expires, encrypted with XChaCha20-Poly1305 under a key derived from the client
  secret, so a new secret leaves the earlier token behind.
- **Without Valkey** each worker asks for a token of its own, with a warning.
- **Without the provider** the earlier token is used while it is valid for 5 s more, with a warning. Then the call fails
  with `ServiceTokenUnavailable`, a transport exception that `ApiClient` turns into `ApiTransportFailed`. A process waits
  5 s after a failure before it asks again, and meanwhile takes a token that another one got.
- No message or exception holds the token, the secret or the body of an answer.

## Act for a user

The events that a consumer causes name the user it acts for in `onbehalfof`, and the audit log shows that user beside the
service. A handler does nothing for it: while it runs, `ServedUser` of `platform-messaging` holds the user of the event it
handles, its `onbehalfof`, else its actor when that is a user. So the user stays named through a chain of services. A step
of a workflow names the user that `TenantStep` of `platform-temporal` gets, such as the founder of a tenant that is being
provisioned. An event of a service on its own names nobody, and neither do those of a service in a request, such as
`service:identity` when the groups of a user follow the group claim: they name the user in their data.

A request to an API cannot name a user a service acts for: the API would have to believe any service about any user.
