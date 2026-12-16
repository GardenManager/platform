# Deploy a cell

The thin chart of the first slice, [deploy/charts/garden-manager](../../deploy/charts/garden-manager), deploys `web`, `identity` and `audit` with their workers into one namespace of a cluster that already runs Argo CD, Traefik, cert-manager, CloudNativePG, External Secrets, the VictoriaMetrics operator and a Redis. Argo CD syncs it from this repository. `deploy/environments/<cell>/values.yaml` holds the settings of a cell. `homelab` is the owner's cluster.

## What the chart creates

| Wave | Resources |
|---|---|
| -3 | The `Password` generator and the `ExternalSecret`s: the passwords of the database roles, the app secrets and the token key of `web` are generated once in the cluster. The OIDC client secret and the Redis password come from the store of the cluster |
| -2 | A CloudNativePG `Cluster` per service, the `Kafka` cluster with its node pool, the certificate of `web`, the `VTSingle` of the traces, the Collector and the Grafana data source |
| -1 | A `KafkaTopic` for every topic of [contracts/events/topics.csv](../../contracts/events/topics.csv) |
| 0 | The migrations of `identity` and `audit`, Argo CD hooks of every sync, as the `owner` role |
| 1 | The deployments, the services, the partition job of `audit`, the IngressRoutes and the alerts |

Argo CD applies a wave only once every resource of the waves before it is healthy, so the migrations finish before the new pods of a version start. The Strimzi operator is an Application of its own, [deploy/argocd/strimzi-operator.yaml](../../deploy/argocd/strimzi-operator.yaml), which reconciles the Kafka resources of the namespace `garden-manager` only.

## First deployment

1. **Provider.** Apply [deploy/authentik/garden-manager.yaml](../../deploy/authentik/garden-manager.yaml) to the Authentik of the cell. It needs the client secret in `GARDEN_MANAGER_OIDC_CLIENT_SECRET`. The blueprint creates the OIDC client, the service account `garden-manager-e2e` and its API token. Copy the key of the token from the admin interface into the password manager; it is the `PROVIDER_API_TOKEN` of the runner.
2. **Store.** Put the same client secret where `externalSecrets.oidcClientSecret` of the values points. The Redis password is already in the store.
3. **Images.** CI publishes `ghcr.io/gardenmanager/{web,identity,audit}:<commit>` for every commit of `main`. Write the commit into the values of the cell with `make image-tag cell=<cell> tag=<commit>` and merge that change. The packages must be public, or the cluster needs a pull secret.
4. **Argo CD.** Apply [deploy/argocd](../../deploy/argocd) once: the `garden-manager` project, the Application of the cell and that of the Strimzi operator. From then on Argo CD syncs every change merged to `main`.
5. **Check.** Argo CD shows both applications Synced and Healthy. Then run the slice test against the cell:

   ```sh
   PROVIDER_API_TOKEN=<token> make test-e2e cell=homelab
   ```

   It starts nothing locally, reads the URLs of [deploy/environments/homelab/e2e.env](../../deploy/environments/homelab/e2e.env) and runs `VerticalSliceTest` only. The other tests use the development pages of `web` and the test users of the blueprints. The Grafana of the cluster asks for a sign-in, so `OPEN_TRACE_LINK=false` checks the trace link without opening it.

## Roll out a version

- **Change.** Every change merged to `main` under `deploy/charts` or `deploy/environments` is rolled out by Argo CD without a command.
- **New images.** A new version of the apps is a change of `images.tag`: `make image-tag cell=<cell> tag=<commit of main>` checks that the registry holds the three images and writes the tag.

## Settings

- **Interim switches.** `interim.allowAllPermissions` and `interim.allTenantsActive` turn on `INTERIM_ALLOW_ALL_PERMISSIONS` and `INTERIM_ALL_TENANTS_ACTIVE`. Until the OpenFGA checker and a source of the tenant statuses exist, the prod configuration denies every permission and `audit` knows no tenant. With them, every signed-in user may do anything in every tenant, which `identity` and `audit` log at `warning` for each check. Turn them on only in a cell without real data.
- **Database.** The relays hold their leader lock on the `-rw` service of the database, directly, without a pooler. With two relays of a service, the other one waits for the lock; `outbox.leader` in VictoriaMetrics shows which one holds it.
- **Retention.** `audit.partitions.retentionMonths` has no default. A drop of a partition is irreversible.

## Start again from a clean namespace

Deleting the namespace `garden-manager` deletes the databases, Kafka and the traces with it. The storage class `longhorn` of the homelab retains released volumes, so delete them as well. Argo CD creates the namespace again and syncs the cell from scratch; the generated secrets are new, and the users of the provider stay.
