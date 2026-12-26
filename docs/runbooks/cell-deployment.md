# Deploy a cell

The umbrella chart [deploy/charts/garden-manager](../../deploy/charts/garden-manager) deploys a whole cell into one namespace: `web`, `identity`, `audit` and `notification` with their relays, consumers, Temporal workers and jobs, and the dependencies that the cell does not have yet. The cluster must already run Argo CD, Traefik, cert-manager and External Secrets, and the operators and servers that [the modes of the dependencies](#dependencies) name.

`make test-chart` lints the chart, renders it and validates the manifests, and `make test-databases` installs it with Argo CD into a throwaway cluster, without Kafka, to check its databases, OpenFGA and Temporal. A whole cell with the slice test was not installed yet.

The GitOps repository of the cluster holds what is specific to a cell: its Argo CD Application, its values and its OIDC client at the provider. The Application takes the chart from `main` of this repository and the values from that repository. For `homelab`, the owner's cluster, that repository is the owner's home-ops.

## Pooled and dedicated cells

A cell is one values file. [values.yaml](../../deploy/charts/garden-manager/values.yaml) documents every setting, and two examples of no real cluster are the place to start:

| Example | Cell | Shows |
|---|---|---|
| [pooled.yaml](../../deploy/charts/garden-manager/examples/pooled.yaml) | Many customers, who sign up themselves | Two or more of each process, routes of Traefik, the Redis of the cluster |
| [dedicated.yaml](../../deploy/charts/garden-manager/examples/dedicated.yaml) | One customer, whose users come by invitation, with the provider of that customer | One of each process, routes of the Gateway API, a Redis of its own |

- `cell.mode` is required. `dedicated` refuses `cell.selfSignup: true`; a pooled cell may set it to `false` too. The mode changes no size and no number of replicas: what runs is what the values say. It is a label of every resource but those of the official charts of OpenFGA and Temporal, `garden-manager/cell-mode`, beside the name of the cell, `garden-manager/cell`.
- The chart refuses a setting it does not know, a value of the wrong shape and a missing setting, and names it. Render a values file before it goes to the cluster:

  ```bash
  docker run --rm -v "$PWD:/repo:ro" -w /repo alpine/helm:4.3.2 template garden-manager deploy/charts/garden-manager --namespace <cell> --values <file below the repository>
  ```

## Dependencies

Each dependency has a `mode`: `installed`, where the chart creates it from the settings below `installed`, or `expected`, where it exists already and the values below `expected` say where. A mode takes effect alone: the chart renders nothing of an expected dependency and ignores the settings of the other mode. A change from one mode to the other moves no data, and Argo CD deletes what the chart no longer renders: Kafka, the Redis and the traces go with their volumes. Only the database cluster stays until somebody deletes it.

| Dependency | `installed` | `expected` |
|---|---|---|
| `postgresql` | One cluster of CloudNativePG with a database for each service, see [Databases](#databases). Needs its operator, 1.30 or later, and for backups the Barman Cloud plugin | One server with the databases `identity`, `audit` and `notification`, each owned by its `<service>_owner`, with the roles `<service>_app` and `<service>_system`, the latter with `BYPASSRLS`; `host`, `port`, and in `secretNames` a Secret with the key `password` for each role. The migration jobs set the privileges of [privileges.sql](../../docker/postgres/privileges.sql) themselves; who runs the server revokes the three large-object functions of [init.sh](../../docker/postgres/init.sh), which needs a superuser, and keeps other roles out of the databases. Never a pooler: the relays and the starter hold a session-level lock |
| `kafka` | One KRaft node of Strimzi with every topic. Needs its operator | `brokers`, of a cluster with every topic of [topics.csv](../../contracts/events/topics.csv), without TLS or credentials, which the clients do not send yet |
| `redis` | One Valkey with a volume and a generated password, open to the pods of the cell and to the namespace of Traefik, `traefikNamespace` | `host`, `port`, `database`, and the password, see [Redis](#what-the-cell-provides). The default |
| `openfga` | The official chart, set up below `openfga-server`, with a database in the cluster of the cell and a generated key | `apiUrl`, and in `secretName` a Secret with the preshared key of the server under the key `key`; empty for a server without authentication |
| `temporal` | The official chart, set up below `temporal-server`, with two databases in the cluster of the cell and certificates of a CA of the cell. Needs cert-manager | `address`, a `namespace` of the cell alone, and in `tlsSecretName` a Secret with `ca.crt`, the CA of the server, and `tls.crt` and `tls.key`, the certificate of the clients; empty for a server without TLS. The certificate of the server has to name the host of `address` |
| `telemetry` | A Collector and a VictoriaTraces of the cell. Needs the VictoriaMetrics operator | `endpoint`, the OTLP/HTTP address of a Collector that adds up deltas as that of the chart does, and `grafanaDatasourceUid`, the Jaeger data source that the trace links open |

The passwords go into a URL as they are, so they must hold no character that a URL escapes.

- **A restart of the installed Redis** makes the cell unavailable for the time it takes: `web` finds no session, and Traefik answers 500. The sessions are in its append-only file and survive. When its 256 MB are full, it drops the expiring keys that were used least recently, such as idle sessions.
- **OpenFGA and Temporal have two switches.** Helm turns an official chart on by a setting of its own, so `openfga-server.enabled` has to be `true` with `openfga.mode: installed` and `false` with `expected`, and `temporal-server.enabled` likewise; the chart refuses anything else. Replicas and resources are settings of the official charts, such as `openfga-server.replicaCount` and `temporal-server.server.replicaCount`. Leave their names, secrets and annotations as they are.
- **The store, the model and the namespace.** In both modes the job `cell-bootstrap` of every sync creates the store `garden-manager-<cell.name>` unless it exists, writes the model of `images.tag` unless it is the latest one, keeps both ids in the ConfigMap `openfga-store`, and creates the namespace of Temporal unless it exists. The services read the ids at their start, so the pods of a new version take its model.
- **A shared OpenFGA or Temporal.** Several cells can use one server, each with its own store and its own namespace. Nothing on the server keeps them apart: the key reaches every store, and a certificate every namespace. Give one server only to cells whose operators may read each other's data. The Temporal that another cell installed lets its clients in once `temporal.installed.clientNamespaces` of that cell names their namespace.
- **`numHistoryShards`** of `temporal-server` is fixed at the first start. Another number needs new databases.

## What the chart creates

| Wave | Resources |
|---|---|
| -3 | The `Password` generator and the `ExternalSecret`s. The passwords of the database roles, the key of OpenFGA, the app secrets and the token key of `web` are generated once in the cluster. The OIDC client secret, the password of an expected Redis, the private key of `notification`, the user and password of the mail server, the client secret of the UI of Temporal and the access to the store of the backups come from the store of the cluster. The `ObjectStore` of a cell with backups. The CA of Temporal. The ServiceAccount of the bootstrap and its ConfigMap |
| -2 | The CloudNativePG `Cluster` of the databases, the `Kafka` cluster with its node pool, the Valkey, the `VTSingle` of the traces, the Collector, the Grafana data source, the certificate of `web` unless `web.tls.secretName` names a Secret, and the certificates and the network policy of Temporal |
| -1 | A `KafkaTopic` for every topic of [contracts/events/topics.csv](../../contracts/events/topics.csv), a `Database` for each service, for OpenFGA and two for Temporal, and the `ScheduledBackup` of a cell with backups |
| 0 | The migrations of `identity`, `audit` and `notification`, as Argo CD hooks of every sync, run as the `owner` role after it set the privileges of the other two; the migration of OpenFGA and the job of the schemas of Temporal, as hooks too |
| 1 | OpenFGA and the four processes of Temporal |
| 2 | The job `cell-bootstrap`, a hook of every sync |
| 3 | The deployments with their disruption budgets, the services, the CronJobs with a run of the partition job of `audit` as a hook of every sync, the UI of Temporal, and the routes |
| 4 | The alerts and recording rules: a `VMRule` for each file of [docker/vmalert/rules](../../docker/vmalert/rules), `audit`, `outbox`, `consumer`, `workflow` and `authz`, for the vmalert of the cluster |

The table lists what the chart creates with every dependency installed. The processes are:

| Process | What it does | More replicas |
|---|---|---|
| `web`, `identity`, `audit`, `notification` | Serve HTTP; only `web` has a route | Share the requests |
| `identity-relay`, `audit-relay` | Publish the outbox to Kafka | Wait for the leader lock |
| `identity-consumer` | Writes authorization tuples from the events | Share the partitions |
| `audit-consumer`, `notification-consumer` | Record the audit events, send the emails | Share the partitions |
| `identity-starter` | Starts the workflows that commands asked for | Wait for the leader lock |
| `identity-worker`, `audit-worker` | Run the workflows and activities | Share the task queue |
| `identity-reconcile`, every night | Repairs the tuples of OpenFGA from the rows | |
| `identity-idempotency-purge`, `audit-purge`, every hour | Delete what is past its retention | |
| `audit-partitions`, `audit-replay`, every hour | Keep the partitions of the audit log and replay its dead letters | |

The servers and the workers have probes. The relays, the consumers and the starter answer no request: they exit when they cannot go on, and Kubernetes starts them again; their alerts tell when they do no work. Each process with more than one replica has a PodDisruptionBudget that lets a drain of a node take one pod at a time.

Argo CD applies a wave only once every resource of the waves before it is healthy. So the migrations finish before the new pods of a version start, and a new cell reports its partitions before its alerts read them.

## What the cell provides

- **Strimzi**, for an installed Kafka. An operator of the `kafka.strimzi.io/v1` API that runs the Kafka version of `kafka.installed.version` and watches the namespace of the cell, or every namespace.
- **Provider.** An OIDC client of the settings of ADR-020 with these properties:
  - confidential;
  - the authorization code flow with refresh tokens;
  - the strict redirect URI `https://<web.host>/oidc/callback`;
  - the strict post-logout redirect URI `https://<web.host>/signed-out`;
  - a logout that ends the session at the provider, so that the next login asks for the password. In Authentik the invalidation flow of the provider has to hold a user logout stage, as `default-invalidation-flow` does; `default-provider-invalidation-flow`, the usual choice, leaves the session and the next login is silent. The user is then signed out of every application of that Authentik;
  - the back-channel logout URI `https://<web.host>/oidc/backchannel-logout`, where the provider supports it, see [Sessions that the provider ends](#sessions-that-the-provider-ends);
  - the scopes `openid`, `profile`, `email` and `offline_access`;
  - a stable UUID as the subject;
  - short-lived access tokens;
  - an `email` claim with `email_verified` true for the emails the cell trusts. Self sign-up refuses every other email.
- **Store.** The client secret is where `externalSecrets.oidcClientSecret` points.
- **Mail server.** An SMTP server that offers TLS, implicit on port 465 or STARTTLS on any other, and a sign-in. Its host and port are `mailer.host` and `mailer.port`, the sender of every email is `mailer.from`, and the user and the password are where `externalSecrets.smtpUsername` and `externalSecrets.smtpPassword` point. The server must accept `mailer.from` as the sender of that user.
- **Key pair of `notification`.** `identity` seals the links of invitations with the public key `notification.publicKey`, and only `notification-consumer` opens them with the private key, where `externalSecrets.notificationPrivateKey` points. This prints a new pair:

  ```sh
  docker run --rm --entrypoint php ghcr.io/gardenmanager/notification:<commit> -r '$pair = sodium_crypto_box_keypair(); echo "public  ", base64_encode(sodium_crypto_box_publickey($pair)), "\nprivate ", base64_encode(sodium_crypto_box_secretkey($pair)), "\n";'
  ```

  Put the private key into the store at once and keep it nowhere else. After a change of the pair, restart `notification-consumer` once the Secret `notification-private-key` is refreshed; the emails that were on their way are dead letters, and their invitations are sent again.
- **Redis**, unless the chart installs it. One server at one address, without Sentinel or Cluster, and a database index of its own. Its password is where `externalSecrets.redisPassword` points, or in the Secret of the namespace that `redis.expected.secretName` names, with the keys `username`, `default` for a Redis without users, and `password`, which must be URL-safe. The services wait 0.5 s for a connect and 1 s for an answer, and use it again at the first request after an outage.
- **Traefik.** Version 3.4 or later, with the CRD provider. It has to
  - reach the Redis from its own namespace, under the name in `redis.expected.host`, for the limit of a client: a network policy of the Redis lets it in;
  - with `routing.kind: gateway`, run the provider of the Gateway API besides that of its CRDs, see [Routes](#routes);
  - see the address of the client as the peer of its connection, such as with `externalTrafficPolicy: Local`;
  - export its metrics with the label of the router (`addRoutersLabels`) to VictoriaMetrics, or nobody sees the refused requests.
- **VictoriaMetrics.** A `-dedup.minScrapeInterval` of at least `1ms`, up to the 60 s of the homelab. The Collector may write several sums of one counter with the same millisecond, which count as restarts of the counter without it.
- **Network.** Entry points of the cluster's network only, in `routing.traefik.internalEntryPoints`, or the port of one in `routing.gateway.internalPort`, for the Jaeger API of the traces, which has no authentication, and for the UI of Temporal. A CNI that enforces network policies: only the clients of the cell may reach Temporal, whose processes talk to each other without TLS; and Kafka has no authentication, and the network policy that Strimzi creates for its listener lets in only the pods of the namespace of the cell. Every one of them can read the addresses of the invited on `notification.send-email.v1`, whose links are sealed, so a cell with real data sends no invitation until Kafka has users and access control lists.
- **Argo CD Application.**
  - Automated sync with prune and self-heal, and `CreateNamespace`.
  - A retry with backoff. At a first sync the operators whose resources the chart creates may still be starting, and a parent Application waits for them only when Argo CD checks the health of Applications.
  - The annotation `argocd.argoproj.io/compare-options: ServerSideDiff=true`. Without it, Argo CD takes the defaults that the webhooks of External Secrets and CloudNativePG write into their resources for differences, and each needs an entry in `ignoreDifferences`, new ones with a new version of the operator.
- **End-to-end runner.** A service account of the provider that may create users, and set the passwords of and delete the users it created; the runner touches no other user. In Authentik that is the global `add_user` and initial permissions of its role on the users it creates. It gets a short-lived API token for each run.

## First deployment

1. **Images.** CI publishes `ghcr.io/gardenmanager/{web,identity,audit,notification,identity-worker,audit-worker,cell-bootstrap}:<commit>` for every commit of `main`, and for a branch run by hand through `workflow_dispatch`. The packages must be public, or the cluster needs a pull secret.
2. **Cell.** Add the values of the cell, with `images.tag` set to that commit, to the GitOps repository of the cluster, together with the Application and the OIDC client.
3. **Check.** Argo CD shows the Application Synced and Healthy. Then run the slice test against the cell, with a file of its runner settings:

   ```sh
   APP_URL=https://<web.host>
   PROVIDER_URL=https://<provider>
   TRACES_URL=https://<telemetry.installed.traces.host>/select/jaeger
   # false when the Grafana of the cell asks for a sign-in: the trace link is checked without opening it
   OPEN_TRACE_LINK=false
   ```

   With the token on the clipboard, so that it stays out of the shell history and of the escape sequences of a bracketed paste, which the runner refuses:

   ```sh
   PROVIDER_API_TOKEN="$(wl-paste --no-newline)" make test-e2e cell=<file>
   ```

   It starts nothing locally and runs only `VerticalSliceTest`. The other tests use the development pages of `web` and the test users of the blueprints. The test creates a tenant, which needs OpenFGA for the permission and Temporal to become active.

## Roll out a version

- **Chart.** Argo CD rolls out every change merged to `main` under `deploy/charts` without a command.
- **New images.** A new version of the apps is a change of `images.tag` in the values of the cell. CI publishes the images of a commit of `main` even when its `ci` check fails, so first check that `ci` passed for the commit and that the registry holds the six images:

  ```sh
  gh api repos/GardenManager/platform/commits/<commit>/check-runs?check_name=ci --jq '.check_runs[].conclusion'
  docker buildx imagetools inspect ghcr.io/gardenmanager/web:<commit>
  ```

## Settings

- **Permissions.** OpenFGA answers the permission checks of `identity` and `audit`. While it is away, every request that requires a permission answers 503. The CronJob `identity-reconcile` writes the tuples of every row again, such as into a new store; run it by hand with `kubectl --namespace <cell> create job --from=cronjob/identity-reconcile reconcile-now`.
- **New tenants.** A Temporal workflow of `identity` provisions them. While Temporal is away, a tenant that a sign-up creates stays `provisioning`, and its founder on the page that waits for it. Its start waits in `workflow_start` and goes through once Temporal is back. [Workflow starts](workflow-starts.md) and [Tenant provisioning](tenant-provisioning.md) handle the alerts.
- **Service clients.** `oidc.serviceClients` maps the clients of the services at the provider to their names, such as `{service-audit: audit}`, so that `identity` and `audit` take their tokens for those of a service. It is empty by default, and a cell leaves it so: no service of the chart calls another one yet. Such a client is confidential, takes the client credentials grant only and gets signed JWT access tokens, also where those of the users are opaque. Nobody but the holder of its secret may get a token of it: Authentik also issues one for the app password of any user whom the policies of the application admit, so there the application needs a policy as in [services.yaml](../../docker/authentik/blueprints/services.yaml). [Service identities](../conventions/service-identities.md) describes the rest.
- **Interim switch.**
  - `interim.allTenantsActive` turns on `INTERIM_ALL_TENANTS_ACTIVE` of `audit`.
  - Without it, `audit` knows no tenant, until a source of the tenant statuses exists.
  - With it, `audit` takes every tenant for active and logs each answer at `warning`.
  - Turn it on only in a cell without real data.
- **Group claim.** `cell.groupClaim` lets the groups of the tenants follow a claim of the access tokens, off by default. [Follow a group claim](#follow-a-group-claim) describes it.
- **Content Security Policy.** Browsers enforce the policy of `web` and report violations to its log, as `A browser reported a violation of the Content Security Policy`. `web.contentSecurityPolicy.reportOnly: true` lets them report only, to try a changed policy; set it back afterwards, since nothing is blocked meanwhile. [Browser security](../conventions/browser-security.md) describes the policy. `form-action` holds the origins of the authorization and the end-session endpoint of the provider: with a provider whose login pages are on another origin, Chromium stops a logout on the way.
- **Failed logins.** The metric `login.failures` of `web` counts them by reason. [Failed logins](#failed-logins) explains the reasons.
- **Rate limits.** `web.rateLimits` holds the logins, returns from the provider, pages of an invitation and logouts that one client address may send in a minute, 120 of each by default, and `identity.rateLimits` the requests of a user, 30; the chart refuses less than 1. Everybody behind one address shares its limits: raise them for a customer whose users come through one address, such as an office with more than about a hundred people who sign in at the same time. Check that the cluster passes the addresses of the clients on, or the whole cell counts as one client: `rate_limit.requests` with the outcome `refused` rises then without an attack. Behind another proxy that is outside the private networks, `web` sees only the address of that proxy. [Rate limits](../conventions/rate-limits.md) lists every limit.
- **Limit of a client.** `edge.rateLimit` holds the requests that one client address may send to `web`: `requestsPerSecond`, 50 on average, and `burst`, 250 at once; the chart refuses less than 1. Traefik answers more with a plain 429. Raise both for a customer whose many users share one address, and keep them above what `web.rateLimits` lets through, about 24 requests for each login with an empty browser cache.
  - Watch `traefik_router_requests_total` with `code="429"` and the router of `web`, whose name begins with the namespace of the cell and `web`.
  - A router over the limit without an attack is a sign that the cluster hides the addresses of its clients.
  - While the Redis is away, Traefik answers 500 to every request of `web`.
- **HSTS.** `web` sends `Strict-Transport-Security` for a year, for `web.host` only: a browser that visited it refuses plain HTTP and an invalid certificate of that host until then.
- **Leader locks.** The relays hold their leader lock on the `-rw` service of the database cluster, directly, without a pooler. With two relays of a service, the second waits for the lock. `outbox.leader` in VictoriaMetrics shows which relay holds it, and `OutboxLeaderMissing` fires when none does for a minute.
- **Restart of the databases.** A change of the resources, the image or some parameters of the `Cluster` restarts it, a standby first where there is one, and with a single instance every service is without its database meanwhile. CloudNativePG first waits up to `smartShutdownTimeout`, 15 s in the chart, for the open sessions, and then cuts them: meanwhile new connections are refused and the readiness of the apps fails. The sync attempts fail while the `Cluster` is degraded, and the retry of the Application finishes the sync afterwards. The relays and the consumer reconnect by themselves.
- **Collector.** It adds up what the threads of a request worker counted, so it runs as one replica with the strategy `Recreate`: a second one would write its own sums to the same series. When it restarts, its counters start from zero: a query misses what a rare counter counted next, unless its new sum is smaller than the one before by an eighth or more. An export that comes meanwhile is lost after about 0.5 s of retries of the SDK, which hold the worker after its response, once for the spans and once for the metrics of a request.
- **Idempotency keys.** The CronJob `identity-idempotency-purge` deletes the keys of `identity` past their 24 hours, with the answers they recorded, at minute 7 of every hour (`identity.idempotencyPurge.schedule`), and then the recorded activities past their 30 days and what is left of deleted tenants. While it fails, those answers stay, with the names and addresses in them.
- **Retention.** `audit.partitions.retentionMonths` has no default. Dropping a partition is irreversible. The replay of the dead letters of `audit`, the CronJob `audit-replay`, reads the same settings, so it never sends back an event of a month past the retention. [Audit partitions](audit-partitions.md#replay-the-dead-letters-of-a-missing-month) runs it by hand.
- **TLS.** `web.tls.secretName` names a TLS Secret of the namespace that covers `web.host`, `telemetry.installed.traces.host` and `temporal.installed.ui.host`, such as a reflected wildcard. Without it, the chart issues `web-tls` from `web.tls.clusterIssuer`.

- **UI of Temporal.** It runs only with a host, `temporal.installed.ui.host`, on the network of the cluster, and only reads. It signs its users in at the provider with a client of its own, `temporal.installed.ui.oidc` and `externalSecrets.temporalUiClientSecret`, with the callback `https://<host>/auth/sso/callback`. Whoever the provider lets into that client sees the workflows of all tenants, which hold ids only, so let in the operators of the cell alone. It does not start while the provider is away.
- **Keys and certificates.** To change the key of the installed OpenFGA, delete the Secret `openfga-api-key`: External Secrets generates another key at once. Then restart `openfga`, `identity`, `identity-consumer`, `identity-worker` and `audit` together; permission checks answer 500 or 503 until all of them run with it. What `identity-consumer` and the workflows try meanwhile fails for good after five attempts, about 15 s: afterwards write the missing tuples with `kubectl --namespace <cell> create job --from=cronjob/identity-reconcile reconcile-now`, and provision a tenant that failed again, as [Tenant provisioning](tenant-provisioning.md) describes. A cell that shares this OpenFGA needs the new key in its own Secret. A key written into the Secret by hand does not stay: External Secrets replaces an edited Secret with another generated one, as it does for the passwords of the databases. cert-manager renews the certificates of Temporal; the servers look for a new one every hour, and the starter and the workers read theirs for each connection. The CA is valid for ten years.
- **Another version of Temporal** comes with a version of this chart. Temporal supports a step of one minor version at a time, so a cell that skipped versions of the chart takes them one after the other.

## Databases

One CloudNativePG `Cluster`, named by `postgresql.installed.name`, holds a database for each service, and those of the installed OpenFGA and Temporal. The operator keeps the roles as the chart declares them; the migration jobs bring the privileges back in line at every sync, and run a migration only when one is pending.

- **Size.** `instances`, `size`, `resources` and `parameters` are of the whole cluster. A dedicated cell starts with one instance; a pooled one takes three, so that a failed node costs a failover and not a restore. `size` can only grow.
- **Standbys.** With more than one instance a commit waits until one standby has it, so the loss of the primary alone loses no confirmed change. Two cases still can: the primary fails together with the standby that had the change, and the primary fails after it went on alone, because no standby was there.
- **Connections.** Every process connects directly. `max_connections` is 200; count the `workers` of each server, three for each Temporal worker, two for each other process, 15 for each replica of OpenFGA and 60 for one replica of each process of Temporal, once more for the pods of a rollout, before you raise the replicas far.
- **A failing migration** fails the sync after about ten minutes of retries. The earlier version runs on. Read `kubectl --namespace <cell> logs job/<service>-migrate`, then set `images.tag` back or forward. A migration that the job applied before stays applied, so the earlier version has to run with it.
- **Delete a cell.** The `Cluster` goes with its Application, with every volume. Its backups stay in the object store, also past their retention, until you delete them there.

### Back up

`postgresql.installed.backup` archives the write-ahead log as it is written, a segment after five minutes at the latest, and makes a base backup when it is turned on and at each time of `schedule`. It needs:

- the [Barman Cloud plugin](https://cloudnative-pg.io/plugin-barman-cloud/) in the namespace of the operator, 0.16 with CloudNativePG 1.30 or later;
- a bucket of an S3 object store, `destinationPath` and `endpointUrl`, which no other cell writes to under the same path. The name of a cluster works once there: CloudNativePG archives nothing into the folder of an earlier one, so a cell that is installed again takes another `name` or path, or the folder is deleted first;
- the access to it, where `externalSecrets.backupAccessKeyId` and `externalSecrets.backupSecretAccessKey` point.

The files are not encrypted by the chart and hold the data of every tenant: give the bucket encryption and an access of its own. A change that turns backups on restarts the instances, which get the container of the plugin. Look after them:

```bash
kubectl --namespace <cell> get backups.postgresql.cnpg.io
```

`ContinuousArchiving` among the conditions of the `Cluster` is false while the write-ahead log cannot be archived. The log then stays on the volume and fills it.

### Restore

A restore makes a new cluster of another name from the backups; it never writes into an existing one. Everything the cell wrote after the time you go back to is lost, in all databases together.

1. Pick the time, in the retention and after the first base backup, or none for the end of the archived log.
2. Change the values: a new `name`, and in `recovery` the earlier name and the time. Leave `backup` as it is.

   ```yaml
   postgresql:
     installed:
       name: postgresql-2
       recovery:
         from: postgresql
         targetTime: "2027-01-31T12:00:00Z"
   # Restarts OpenFGA and Temporal, which would stay connected to the earlier cluster.
   openfga-server:
     podAnnotations: {garden-manager/postgresql: postgresql-2}
   temporal-server:
     server:
       podAnnotations: {garden-manager/postgresql: postgresql-2}
   ```

3. Argo CD creates the new cluster, waits until it is healthy, runs the migrations on it and rolls the services over to it. Until then they use the earlier one, if it still runs. If it does not, the sync goes on after the services run and waits for step 5.
4. An installed OpenFGA is restored with the services. Repair the tuples of an expected one from the restored rows: `kubectl --namespace <cell> create job --from=cronjob/identity-reconcile reconcile-now`.
5. Check the cell, then delete the earlier cluster, which Argo CD leaves: `kubectl --namespace <cell> delete cluster.postgresql.cnpg.io postgresql`. Its backups stay in the store.

- The new cluster has its own folder in the store, and a base backup of its own at once. `recovery` has no effect on it any more, and may stay in the values.
- In a new namespace, as after the loss of the cluster, the generated passwords are new, and the operator sets them on the restored roles.
- Kafka is not restored. An event that a consumer handled after the restored time is not delivered again, so what it wrote, such as an entry of the audit log, is lost.
- An installed Temporal is restored with the services, so its workflows go on from that time. In an expected one, a workflow of a tenant created after that time fails, since its row is gone.

## Routes

`routing.kind` says how requests from outside reach `web`, the only service with a route, the Jaeger API of the traces when `telemetry.installed.traces.host` is set, and the UI of Temporal when `temporal.installed.ui.host` is. Everything else that the chart renders stays the same.

- **`traefik`**, the default: an `IngressRoute` for each host on the entry points of `routing.traefik.entryPoints` and `routing.traefik.internalEntryPoints`.
- **`gateway`**: a `Gateway` of the cell with a listener for each host, which ends TLS with the certificate of the cell, and an `HTTPRoute` for each, of the v1 API in its standard channel.
  - The gateway has to be a Traefik whose providers of the Gateway API and of its CRDs both run: the Gateway API has no limit of a client, so the route of `web` takes the `Middleware` `client-limit` through an `ExtensionRef`. Another gateway refuses that filter.
  - `routing.gateway.port` and `routing.gateway.internalPort` are the ports on which the entry points listen in the container of Traefik, such as 8443, not those of its Service.
  - **Log no query.** The link of an invitation carries its token in the query. An `IngressRoute` keeps such a request out of the access log and the traces of Traefik; an `HTTPRoute` cannot. Before a cell uses these routes, turn the access log and the tracing of that Traefik off, or keep the query out of them.
- `routing.annotations` go on every route, and on the `Gateway`.

## Follow a group claim

The provider of a cell may already know who belongs together, such as from the directory of the customer. A cell can map the values of a claim of the access token to groups of its tenants:

```yaml
cell:
  groupClaim:
    enabled: true
    name: groups
    mappings:
      # Riverside Allotments, group Pruners
      - {value: plots-prune, tenant: 01JF3Q7X8Y9Z0A1B2C3D4E5G2B, group: 01JF3Q7X8Y9Z0A1B2C3D4E5G3C}
```

- **Ids.** The tenant and the group are named by their ids, which the URLs of `web` show, so they must exist before the mapping, and another name changes nothing. A value may map to several groups, and a group may have several values. Values are compared as they are, in upper and lower case.
- **When.** Each login adds the member to the mapped groups that the claim names and takes them out of those that only the claim put them into. Accepting an invitation adds the new member to their groups at once. Each refresh of the tokens by `web` counts as a login here, so for an active user a change in the directory waits about the lifetime of an access token, when the provider puts the current groups into a refreshed token, as authentik does. A provider that repeats the claims of the login, as Ory Hydra does, makes it wait for the next login, 12 hours at most.
- **Who.** Only members of the tenant. The claim creates no tenant, no membership and no group, and an admin of the organization without a membership joins no group.
- **By hand.** Whoever manages the groups may add and remove anyone as before. A member added by hand stays whatever the claim says, also one whom the claim had put into the group before. A member of the claim who is removed by hand comes back at the next login that names the group.
- **Permissions.** A group may hold any role, that of the administrator included, so whoever sets the values at the provider decides who administers the tenant. Where the provider joins several directories, make sure that none of them can set a value that is meant for another.
- **Take it back.** After a mapping is removed, each user leaves the group at their next login. With `enabled: false` a login changes nothing, and the members of the claim stay. To take every group of the claim back, leave it enabled with an empty list until the users logged in again.
- **Mistakes.** The chart refuses a mapping without a value or with an id that is no ULID, and `identity` checks the mappings again in `/health/ready`, so a rollout with an invalid one stops while the old pods serve. A group that does not exist, a full group and a tenant that is not active are skipped with a line in the log of `identity`.
- **Failures.** A login never fails for its groups. What did not succeed, is logged, and the next login tries again: a revocation while OpenFGA is away leaves the user in the group, and a grant leaves them listed without its permissions.
- **Size.** The mappings are one environment variable, which Linux limits to 128 KiB, about a thousand mappings.

### Large claims

The access token, or the answer of the userinfo endpoint with `oidc_user_info`, must carry the claim. Providers limit how many groups they put into it:

| Provider | Limit | What `identity` does |
|---|---|---|
| Entra ID | Above 200 groups, nested ones included, a JWT carries no `groups` claim but names it in `_claim_names`, as OpenID Connect Core 5.6.2 defines it | Changes nothing and logs a warning. It does not call the other source |
| Okta | 100 groups. Above it, reports differ between a failed request and a shortened list | A shortened list looks like a complete one, so the user leaves the groups that it lacks |

- Let the provider put only the groups into the claim that a mapping names, such as with a filter or an assignment to the application. That also keeps the token small, which travels in a header of every request.
- A missing claim, `null` and an empty list mean that the user has no groups. A provider that leaves the claim out for another reason, such as a scope that was not granted, therefore takes every group of the claim back.
- A claim that is neither a text nor a list, such as a number or an object, changes nothing and logs a warning. Items of a list that are no text are ignored.

## Sessions that the provider ends

A session may end at the provider without `web`: an administrator ends it, the user is deactivated, or the user logs out of another application. With OIDC back-channel logout the provider then posts a logout token to `POST https://<web.host>/oidc/backchannel-logout`, and `web` ends its own session, with its tokens, at the next request of that browser. Without it a session of `web` lives on for an hour without a request, or 12 hours after the login.

- **Authentik.** Set the logout URI of the provider of `web` to that address and the logout method to back-channel. The invalidation flow with a user logout stage, which the client needs anyway, is what makes a logout from another application count: that application's provider needs such a flow too.
- **Address.** The provider posts itself, without the browser, so it has to reach `web` and trust its certificate. A provider in the same cluster may use the address of the service of `web` inside it, `http://web.<namespace>.svc:8080/oidc/backchannel-logout`.
- **Rate limit.** Through Traefik the requests count as one client of `edge.rateLimit`, 50 a second and 250 at once by default. Authentik sends a refused one again, up to five times with a growing delay, as read in its source, so logouts could only get lost when many thousands of sessions end at once.
- **Not every provider can.** The discovery document of one that does announces `backchannel_logout_supported`. Those of Microsoft Entra ID and Google do not. `web` takes only a token with a `sid` and an `exp`, so it refuses that of Ory Hydra, which has no `exp`. Keycloak sends none for a logout from another application, because `web` asks for `offline_access`. For these the hour and the 12 hours stay the bound.
- **See that it works.** End a session as an administrator and open a page of `web` in its browser: it asks for a login, and `web` logs `The provider ended the session of <principal id>`. A refused token is a 400 and the line `The back-channel logout token was refused` or `could not be verified`, with the reason.
- **Audit.** The logout is an entry of the log of the cell only when the browser comes back while its access token is valid, see [Logins and logouts](../conventions/audit.md#logins-and-logouts).

## Failed logins

When the browser returns from the provider and no login comes of it, `web` counts it in `login.failures` and logs the warning `A callback of the provider ended without a login`, both with one of these reasons:

| Reason | What happened | Where to look |
|---|---|---|
| `unknown-state` | The callback names no login that its session started: a reloaded or old page, a browser without the cookie, or somebody who calls the URL | A few are normal. Many point to lost sessions or to somebody trying |
| `provider-error` | The provider refused the login, answered with another issuer or without a code, or its discovery document cannot be read | The log of the provider |
| `code-exchange` | The exchange of the code failed, or the ID token, the keys or the claims of the user are not valid | The client secret, the endpoints of the provider and the clocks |
| `login-hook` | `identity` did not take the login, could not record it in the audit log, or refused it over the limit `identity.rateLimits.logins` | The line at `critical` of `web` in the same trace, then the log of `identity`, which has none when `web` could not reach it |
| `internal-error` | `web` itself failed, such as without its Redis | The line at `critical` in the same trace |

- The line holds no text of the request or the provider. For the first three reasons the cause is in the `info` line `Authenticator failed.` of the same trace. Only a callback with a parameter that is no text, such as `state[]=x`, has no such line: it answers 400.
- A wrong password or an unknown user never comes back to `web`. Only the provider knows of them.
- A callback over the limit of `web.rateLimits` is not here but in `rate_limit.requests`.
- A reason that never occurred since `web` started has no series yet.

## Replace the token key of web

`WEB_TOKEN_KEY` encrypts the tokens of the sessions in Valkey and the cookie that keeps the token of an invitation during the login. There is one key at a time: what the earlier key encrypted cannot be read any more. Replace it when it may have leaked. A leaked key alone opens nothing, since the ciphertexts are in Valkey.

After the change:

- Every session ends at its next call of an API: the user goes to the provider and, while their session there lasts, returns to the same page without a password. What they had typed into a form is back after that, as [Forms](../conventions/forms-and-tables.md#a-login-that-expired-meanwhile) describes.
- A user who opened an invitation and did not accept it yet opens the link of the email again.
- The earlier tokens stay unreadable in Valkey until their sessions expire, an hour after the last request.

In a cell:

1. Delete the Secret. External Secrets generates a new one:

   ```bash
   kubectl --namespace <cell> delete secret web-token-key
   ```

2. Wait until it is there again:

   ```bash
   kubectl --namespace <cell> wait --for=create --timeout=60s secret/web-token-key
   ```

3. Restart `web`, which reads the key at its start:

   ```bash
   kubectl --namespace <cell> rollout restart deployment/web
   ```

While pods with both keys run, neither reads the tokens of the other, so a user may have to sign in twice, or sees an error page until the rollout is done.

When the key leaked together with the content of Valkey, the tokens themselves are known. Also end the sessions of the users at the provider and revoke their refresh tokens there: a refresh token outlives the session of `web`.

In development, put the output of `openssl rand -base64 32` into `WEB_TOKEN_KEY` of `.env` and run `make up`.

## Start again from a clean namespace

Deleting the namespace of the cell deletes its databases, Kafka and traces. A storage class that retains released volumes, such as `longhorn` of the homelab, keeps those volumes, so delete them as well. Argo CD then creates the namespace again and syncs the cell from scratch. The generated secrets are new; the users of the provider stay.
