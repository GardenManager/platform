# Browser security

What `web` tells browsers to refuse, and what that asks of a screen. The module `BrowserSecurity` of `apps/web` sets the
headers; `SecurityHeadersTest` of `web` and of `tests/e2e` fail when one is missing.

## Headers of web

| Header | Value | On |
|---|---|---|
| `Content-Security-Policy` | [the policy](#the-policy) | every HTML document |
| `Strict-Transport-Security` | `max-age=31536000`, for the host of `web` only | every answer |
| `X-Content-Type-Options` | `nosniff` | every answer |
| `X-Frame-Options` | `DENY`, for browsers without `frame-ancestors` | every answer |
| `Referrer-Policy` | `same-origin`; the link of an invitation and a page over a [rate limit](rate-limits.md), whose URL may hold a token, have the stricter `no-referrer` | every answer |
| `Permissions-Policy` | the features that ask the user or read a device are off, such as the camera, the clipboard and the location | every answer |

- `SecurityHeaders` sets them on every answer of Symfony. Caddy answers the files of `public/assets` in the prod image
  without Symfony: `config/assets.caddyfile` gives them `nosniff` and `Strict-Transport-Security`.
- A module that needs a feature, such as the location for a map, allows it for `self` in `SecurityHeaders::HEADERS`.
- The session cookie `__Host-gm_session` is `Secure`, `HttpOnly` and `SameSite=Lax`, with the path `/` and no domain, as
  its prefix requires. So are `__Secure-gm_invitation`, for its own path, and `__Host-gm_signed_out`. A new cookie has the
  prefix `__Host-` too, unless a script must read it, as `gm_sidebar`, which holds no secret.

## Headers of a service API

`ResponseHeaders` of `platform-api` sets `X-Content-Type-Options: nosniff` and `Cache-Control: no-store` on every answer
of every service, a problem included.

## The policy

| Directive | Allows |
|---|---|
| `default-src` | nothing |
| `script-src` | files of `web` and inline scripts with the nonce of the page |
| `style-src` | files of `web` and, by its hash, the style sheet of Turbo's progress bar |
| `img-src`, `connect-src` | `web` |
| `form-action` | `web` and the origins of the authorization and the end-session endpoint that discovery announces |
| `frame-ancestors`, `base-uri` | nothing |

There is no `unsafe-inline`, `unsafe-eval` or `data:`, and no other exception. What that asks of a screen:

- No `<script>`, no `on…` attribute, no `<style>` and no `style` attribute in a template: `InlineCodeTest` refuses them.
  Behaviour is a Stimulus controller. A value of a CSS variable is a class such as `[--sidebar-width:16rem]`; a script
  may set `element.style`, which the policy does not cover.
- No CSS imported from JavaScript, neither in `assets/app.js` nor by `autoimport` of `assets/controllers.json`: the import
  map loads it as a script from a `data:` URL. `base.html.twig` links each style sheet.
- An `importmap()` call passes `{nonce: csp_nonce()}`. The nonce is made at its first use in a request and belongs to that
  request, so two requests of one worker never share one.
- A module that needs another origin, such as the tiles of a map, adds it to the pages of that module only.

Turbo Drive keeps the document, and so its policy with the nonce of the first page, across its visits. The nonces of later
answers mean nothing in it. That works because nothing inline is new in a later answer: Turbo compares scripts without
their nonces, and a changed import map, after a deployment, loads the page again (`data-turbo-track="reload"`). An inline
script in the body of a page would run on a full load and be blocked after a visit.

A browser checks `form-action` for the redirects that answer a form too, so the provider is in it for the logout and for a
form sent without a login. The origins are cached for an hour, and while discovery fails that of `OIDC_ISSUER` is used. A
provider that leads on from these endpoints to a host of another origin is not covered.

## Reports

Browsers report each violation to `/csp-reports`, which needs no login. `ReportController` logs it as a warning with the
directive, what was blocked and the page, without the query of any URL. The log takes 60 reports a minute from all senders
together, and the counter `csp.reports` counts them all by `outcome`, `logged` or `suppressed`. Anybody can send a
report, and browser extensions cause some, so a single one proves nothing.

`CSP_REPORT_ONLY=true`, `web.contentSecurityPolicy.reportOnly` of the chart, lets browsers report without enforcing, to
try a changed policy.

## Checks

- `BrowserTestCase` fails every test of `tests/e2e` in which any document of a page of `web` violates the policy; a test that
  causes one on purpose names it with `expectPolicyViolation()`. A new screen is covered once a browser test opens it.
- `ContentSecurityPolicyTest` of `tests/e2e` walks a login, a frame, a Live Component and a logout, shows the progress bar
  in several slow visits, and injects scripts that must not run.
- An update of Turbo that changes the style of its progress bar changes the hash `ContentSecurityPolicy::PROGRESS_BAR`; the
  console names the new one, and the test of the slow visits fails until it is there.

In development, Symfony's exception page has no policy, since its scripts and styles are inline, and the output of
`dump()` in a page is blocked.
