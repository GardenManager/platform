# First cell operator

## Before serving traffic

Apply the identity migrations. Run the bootstrap command as the identity application role in a private console. Its standard output contains a secret. Disable job log collection, shell tracing and terminal recording for this step. Do not pipe it into a log or an artifact.

For an existing installation, use the original `CELL_NAMESPACE`. Every service and the web application derive UUIDv5 principal IDs from it. Changing it changes every principal ID. Before first issuance there is no stored namespace to compare against, so recover the original setting from the deployment configuration.

On a new cell, either supply a dedicated random UUID or leave the setting empty for the one-off command. Generation requires an empty cell with no users or organizations. Keep the application offline until the generated UUID is configured everywhere. Development Compose already supplies a namespace. Do not use that development default for another installation.

## Issue

In development, enter the running identity container with `make sh service=identity`. Inside the container run

```sh
php bin/console identity:cell:bootstrap
```

The first line gives the fixed `CELL_NAMESPACE`. Set it on every application before starting a new cell. The command does not edit environment files. The second line contains the single-use token. Transfer it directly to the intended operator over a private channel. Only the SHA-256 digest remains in the database. No login grants operator rights on its own.

The token expires after 24 hours. If it expires unused, run the command with `--reissue` and the original namespace. A lost token cannot be recovered or replaced before expiry. After redemption the command always refuses further issuance.

## Redeem

1. Authenticate with the cell's provider and complete the login hook (`POST /identity/v1/me/session`, also called by `web` at login).
2. With the same user's bearer access token, send `POST /identity/v1/me/redeem-bootstrap-token` on the API host. The JSON body has one string field, `token`. Use a client that keeps it out of history and logs. Keep it out of the URL.
3. Expect 204 with no body. A second request fails, also with an `Idempotency-Key`, which this endpoint ignores. An unknown, expired, replaced or spent token returns 400 `bootstrap-token-invalid`. A missing login record returns 404 `user-not-found`. A missing or rejected bearer token returns 401.

Each principal has five attempts in a fixed one-minute window across replicas. On 429 `too-many-requests`, wait for the seconds in `Retry-After`. A failed limiter returns 503 and grants nothing.

The authenticated operator with a verified email may create an organization through `POST /identity/v1/organizations` even with `SELF_SIGNUP=false`. This does not enable personal sign-up or grant tenant permissions. Until the authorization integration is available, the production permission checker denies the follow-up organization read. The resulting 403 rolls back the entire request, so no organization is created. The bootstrap endpoint itself needs no OpenFGA permission.

## Verify

As the identity application role, check `cell_bootstrap.operator_id` against the intended principal ID and check the ordered `bootstrap_audit` events. The digest is cleared at redemption. The local audit records issuance, replacement and redemption in the transaction that changes the cell. It contains no token or digest.
