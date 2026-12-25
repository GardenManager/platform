# Rate limits

How `web` and the service APIs limit the requests of one client. `PlatformRateLimitBundle` of `packages/platform-rate-limit` counts them in Valkey, so every instance of an application shares the counters. In front of them, Traefik limits [a client as a whole](#at-the-edge).

## The limits

| Limiter | Counts | Per | Default | Setting | Without Valkey |
|---|---|---|---|---|---|
| `login-start` of `web` | every login that starts at the provider: `/login`, `/oidc/start` and any page opened without a login | client address and minute | 120 | `LOGIN_STARTS_PER_ADDRESS_AND_MINUTE` | passes |
| `login-callback` of `web` | `/oidc/callback` | client address and minute | 120 | `LOGIN_CALLBACKS_PER_ADDRESS_AND_MINUTE` | passes |
| `invitation` of `web` | `/invitation`, with and without a login | client address and minute | 120 | `INVITATION_PAGES_PER_ADDRESS_AND_MINUTE` | passes |
| `logout` of `web` | `POST /logout` | client address and minute | 120 | `LOGOUTS_PER_ADDRESS_AND_MINUTE` | passes |
| `invitation-token` of `identity` | `POST /v1/me/preview-invitation` and `POST /v1/me/accept-invitation` together | principal and minute | 30 | `INVITATION_TOKENS_PER_USER_AND_MINUTE` | passes |
| `invitation-request` of `identity` | creating an invitation and sending it again, together, refused requests included | principal and minute | 30 | `INVITATION_REQUESTS_PER_USER_AND_MINUTE` | passes |
| `login` of `identity` | `POST /v1/me/session`, a completed login, and not the renewal after a refresh | principal and minute | 30 | `LOGINS_PER_USER_AND_MINUTE` | passes |
| `logout` of `identity` | `DELETE /v1/me/session` | principal and minute | 30 | `LOGOUTS_PER_USER_AND_MINUTE` | passes |
| `tenant-switch` of `identity` | `POST /v1/tenants/{tenantId}/me/session`, a page of another tenant than the last one | principal and minute, in all tenants | 30 | `TENANT_SWITCHES_PER_USER_AND_MINUTE` | passes |
| `bootstrap` of `identity` | `POST /v1/me/redeem-bootstrap-token` | principal and minute | 5 | none | 503 |
| `invitation-sender` of `identity` | the emails of invitations that a user sends, in all of their tenants | principal and hour | 20 | `INVITATION_EMAILS_PER_USER_AND_HOUR` | 503 |
| `invitation-tenant` of `identity` | the emails of invitations of a tenant | tenant and day | 100 | `INVITATION_EMAILS_PER_TENANT_AND_DAY` | 503 |

A cell sets them in its values, `web.rateLimits`, `identity.rateLimits` and `identity.invitationEmails`; [Deploy a cell](../runbooks/cell-deployment.md#settings) tells when to change them.

What they do not limit:

- The guessing of passwords. A wrong password never reaches `web` or an API; the provider has to slow it down.
- `/csp-reports`, `/login/failed`, `/signed-out` and every other route. Only the limit at the edge covers them.
- `/oidc/backchannel-logout`. The provider posts one request there for each session that it ends, all from one address, so at the edge it is one client. [Sessions that the provider ends](../runbooks/cell-deployment.md#sessions-that-the-provider-ends) tells what that means for many at once.
- An address in a service API. `web` calls it for every user from its own address, so an API counts principals only. A request without a valid token is a 401 that only the edge counts, in development; a cell does not route the APIs.

## The client

The address is that of `Request::getClientIp()`: the peer of the connection, or what `X-Forwarded-For` names when the peer is one of `TRUSTED_PROXIES`, from the right, the first address that is no trusted proxy. So a client that sends the header itself changes nothing. An IPv6 client counts by its /64 network, since it has every address of it.

Everybody behind one address shares its limits, such as an office behind NAT. When a cluster hides the addresses of its clients, the whole cell is one client.

## The answer

- A limit is at least 1. A window begins with the first request and ends after its length. Refused requests count too, but do not extend it.
- An API answers the 429 problem `too-many-requests` with `Retry-After`. The OpenAPI document declares it for each limited operation, and the 503 for one that is refused without Valkey.
- `web` answers a page with the status 429, the seconds to wait and `Retry-After`, or a toast to a form that Turbo submits. A refused login start or callback starts no session. Reloading the page after the wait goes on with the login; after a callback only while the provider still takes its code, else the user signs in again. The page has `Referrer-Policy: no-referrer` and `no-store`, since its URL may hold the token of an invitation or that code. A 429 of an API shows the same way, but for that of a completed login, which `web` undoes and answers with a page of 500, and that of a switch of the tenant: the page opens, and the switch has no entry in the audit log.
- The metric `rate_limit.requests` counts the requests by `limiter` and `outcome`: `refused` over the limit, `uncounted` when Valkey did not count, also for an email of an invitation, whose limiter then is `invitation-email`. Requests within the limit are not in it.
- The first refusal of a window is a warning in the log. Neither the log nor the metric names the address.

## At the edge

The middleware `client-limit` of Traefik limits all requests of one client to `web` and the service APIs together: 50 a second on average and 250 at once. It is the first middleware of each of their routers. The other hosts, such as Authentik and Grafana, have no limit.

| | Development | A cell |
|---|---|---|
| Definition | [client-limit.yaml](../../docker/traefik/dynamic/client-limit.yaml) | the `Middleware` of the chart |
| Rate and burst | fixed in that file | `edge.rateLimit.requestsPerSecond`, `edge.rateLimit.burst` |
| Routers | `web`, `web-secret` and that of every service API | the routes of `web`; the route of the traces is of the cluster's network only and has none |
| Refused requests | `traefik_router_requests_total` with `code="429"` by `router`, in VictoriaMetrics with `obs` | the same metric, where the cluster collects the metrics of its Traefik |

- **The client** is the peer of the connection to Traefik, or its /64 network for IPv6. Traefik does not read `X-Forwarded-For` for it. Behind a load balancer or proxy that hides the addresses, everybody is one client.
- **The answer** is a plain `Too Many Requests` with the status 429 and `Retry-After`, no page of `web` and no problem document. So the limit is looser than those of `web`: 120 logins a minute with empty browser caches are about 48 requests a second, since the first page of a browser takes about 24, 20 of them assets.
- **The count** is in Valkey, one for all routers and all instances of Traefik, under `rate:<middleware>:<address>`, where the middleware is `client-limit@file` in development and carries the namespace of the cell and `@kubernetescrd` in a cluster. Without Valkey every request to these routers is a 500 after up to about 2 s, while the other hosts go on.
- **The average is not a hard bound.** Traefik forgets a client that sent nothing for 2 s, so it starts with the whole burst again: a client that sends 250 requests and then waits gets about 125 a second through. A burst of at most twice the rate closes that.
- **In development** `web` calls the APIs through Traefik, so for their limit all its users are one client. In a cell it calls them inside the cluster.

A new service gets the limit from the template. `make test-edge` fails for a router of `web` or an API without it.

## Add a limit

1. Name the limiter in `config/packages/platform_rate_limit.yaml` of the application:

   ```yaml
   platform_rate_limit:
       key_prefix: 'identity:limit:'
       limiters:
           plant-import:
               limit: '%env(int:PLANT_IMPORTS_PER_USER_AND_MINUTE)%'
               by: principal
               without_valkey: allow
               routes: [import_plants]
   ```

   `by` is `address` for a route without a login, counted before the firewall, and `principal` otherwise. `seconds` sets another window than a minute. A route has one limiter.
2. Decide what happens without Valkey. `refuse` is for a limit that protects a secret or something that costs others, such as an email.
3. Add the setting with its default to the Symfony `.env` and to the values of the chart, where `make test-chart` compares the two, and the limiter to the table above.
4. Test that a request over the limit is refused, and another client is not, as `RateLimitTest` of `web` and `identity` do.

Something that is no request, such as an email, takes the service `platform_rate_limit.factory.<name>`, a `RateLimiterFactoryInterface` of Symfony; a request that no route tells takes `platform_rate_limit.limit.<name>`, as `LimitLoginStarts` of `web` does.
