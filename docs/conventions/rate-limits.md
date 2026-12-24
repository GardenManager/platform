# Rate limits

How `web` and the service APIs limit the requests of one client. `PlatformRateLimitBundle` of `packages/platform-rate-limit` counts them in Valkey, so every instance of an application shares the counters.

## The limits

| Limiter | Counts | Per | Default | Setting | Without Valkey |
|---|---|---|---|---|---|
| `login-start` of `web` | every login that starts at the provider: `/login`, `/oidc/start` and any page opened without a login | client address and minute | 120 | `LOGIN_STARTS_PER_ADDRESS_AND_MINUTE` | passes |
| `login-callback` of `web` | `/oidc/callback` | client address and minute | 120 | `LOGIN_CALLBACKS_PER_ADDRESS_AND_MINUTE` | passes |
| `invitation` of `web` | `/invitation`, with and without a login | client address and minute | 120 | `INVITATION_PAGES_PER_ADDRESS_AND_MINUTE` | passes |
| `logout` of `web` | `POST /logout` | client address and minute | 120 | `LOGOUTS_PER_ADDRESS_AND_MINUTE` | passes |
| `invitation-token` of `identity` | `POST /v1/me/preview-invitation` and `POST /v1/me/accept-invitation` together | principal and minute | 30 | `INVITATION_TOKENS_PER_USER_AND_MINUTE` | passes |
| `invitation-request` of `identity` | creating an invitation and sending it again, together, refused requests included | principal and minute | 30 | `INVITATION_REQUESTS_PER_USER_AND_MINUTE` | passes |
| `logout` of `identity` | `DELETE /v1/me/session` | principal and minute | 30 | `LOGOUTS_PER_USER_AND_MINUTE` | passes |
| `bootstrap` of `identity` | `POST /v1/me/redeem-bootstrap-token` | principal and minute | 5 | none | 503 |
| `invitation-sender` of `identity` | the emails of invitations that a user sends, in all of their tenants | principal and hour | 20 | `INVITATION_EMAILS_PER_USER_AND_HOUR` | 503 |
| `invitation-tenant` of `identity` | the emails of invitations of a tenant | tenant and day | 100 | `INVITATION_EMAILS_PER_TENANT_AND_DAY` | 503 |

A cell sets them in its values, `web.rateLimits`, `identity.rateLimits` and `identity.invitationEmails`; [Deploy a cell](../runbooks/cell-deployment.md#settings) tells when to change them.

What they do not limit:

- The guessing of passwords. A wrong password never reaches `web` or an API; the provider has to slow it down.
- `/csp-reports`, `/login/failed`, `/signed-out` and every other route. A limit of the whole client belongs to the edge.
- An address in a service API. `web` calls it for every user from its own address, so an API counts principals only, and a request without a valid token is a 401 that nothing counts.

## The client

The address is that of `Request::getClientIp()`: the peer of the connection, or what `X-Forwarded-For` names when the peer is one of `TRUSTED_PROXIES`, from the right, the first address that is no trusted proxy. So a client that sends the header itself changes nothing. An IPv6 client counts by its /64 network, since it has every address of it.

Everybody behind one address shares its limits, such as an office behind NAT. When a cluster hides the addresses of its clients, the whole cell is one client.

## The answer

- A limit is at least 1. A window begins with the first request and ends after its length. Refused requests count too, but do not extend it.
- An API answers the 429 problem `too-many-requests` with `Retry-After`. The OpenAPI document declares it for each limited operation, and the 503 for one that is refused without Valkey.
- `web` answers a page with the status 429, the seconds to wait and `Retry-After`, or a toast to a form that Turbo submits. A refused login start or callback starts no session. Reloading the page after the wait goes on with the login; after a callback only while the provider still takes its code, else the user signs in again. The page has `Referrer-Policy: no-referrer` and `no-store`, since its URL may hold the token of an invitation or that code. A 429 of an API shows the same way.
- The metric `rate_limit.requests` counts the requests by `limiter` and `outcome`: `refused` over the limit, `uncounted` when Valkey did not count, also for an email of an invitation, whose limiter then is `invitation-email`. Requests within the limit are not in it.
- The first refusal of a window is a warning in the log. Neither the log nor the metric names the address.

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
