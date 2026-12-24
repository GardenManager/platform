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

1. Sign in to `web`, which creates the user record. Without `web`, send `PUT /identity/v1/me/session` with the bearer access token of the cell's provider; `POST` on that path would record a login.
2. With the same user's bearer access token, send `POST /identity/v1/me/redeem-bootstrap-token` on the API host. The JSON body has one string field, `token`. Use a client that keeps it out of history and logs. Keep it out of the URL.
3. Expect 204 with no body. A second request fails, also with an `Idempotency-Key`, which this endpoint ignores. The user is then the operator of the cell: the row of the cell names them, and OpenFGA holds `cell:<CELL_NAMESPACE>#operator@user:<principal id>`. When OpenFGA does not answer, the request succeeds all the same, and the projector of `identity` or its daily reconcile writes the tuple. An unknown, expired, replaced or spent token returns 400 `bootstrap-token-invalid`. A missing login record returns 404 `user-not-found`. A missing or rejected bearer token returns 401.

Each principal has five attempts in a fixed one-minute window across replicas. On 429 `too-many-requests`, wait for the seconds in `Retry-After`. A failed limiter returns 503 and grants nothing.

The authenticated operator with a verified email may create an organization through `POST /identity/v1/organizations` even with `SELF_SIGNUP=false`. This does not enable personal sign-up or grant tenant permissions. Until the authorization integration is available, the production permission checker denies the follow-up organization read. The resulting 403 rolls back the entire request, so no organization is created. The bootstrap endpoint itself needs no OpenFGA permission.

The operator reads the [audit log of the cell](../conventions/audit.md#the-audit-log-of-the-cell) with `GET /audit/v1/cell/audit-entries` on the API host and their bearer access token. Nobody else can. It needs OpenFGA, which the chart does not run yet, so until then a cell answers 503.

## Verify

As the identity application role, check `cell_bootstrap.operator_id` against the intended principal ID. The digest is cleared at redemption.

The audit log of the cell shows the rest: `GET /audit/v1/cell/audit-entries?resourceType=identity.cell-bootstrap` lists the issue as a `create` and each replacement and the redemption as an `update`, and `resourceType=identity.cell` the grant of the operator. `identity` writes each event in the transaction that changes the cell, and it contains no token or digest. The entries appear once `identity-relay` and `audit-consumer` run, so those of a token issued before the cell serves traffic wait in the outbox until then. The retention of the audit log drops them in time.
