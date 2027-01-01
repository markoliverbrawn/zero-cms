# Zero CMS Deployment Contract

This is what every provider toolkit under `deploy/<provider>/` must deliver to the app. It covers
the app's requirements only, not how a cloud meets them. A toolkit is correct if it meets every
**MUST** below. How it does so (Cloud Run or ECS, Cloud Scheduler or EventBridge) is up to that
toolkit alone.

Everything here comes from the app code; the source is cited in each case. If the code and this
document disagree, the code wins. Fix this document in the same change.

## 1. Steps

Each provider implements the same steps, one script per step. `setup.sh` runs them in this order:

| Step        | Delivers                                                                 |
|-------------|--------------------------------------------------------------------------|
| `project`   | An authenticated session and the provider's required APIs/services enabled |
| `storage`   | An object store for uploads; exports the `STORAGE_*` values in §3.2      |
| `database`  | A reachable MySQL 8 database; exports the `DB_*` values in §3.1          |
| `service`   | The web workload running the shared image (§2), plus the one-off jobs (§5) |
| `scheduler` | The two recurring HTTP triggers (§4)                                     |
| `domains`   | Optional. Custom-domain routing to the web workload                      |

Settings, secret generation and validation live in the provider's `config.sh`, which every step
sources; utilities that know nothing about any cloud live in `deploy/lib/common.sh`.

A step's only output is the environment variables it exports for the steps after it. A later step
MUST NOT check which option an earlier step used (for example, `service` never asks whether the
database is Cloud SQL or Aiven). Options within a step live under `deploy/<provider>/<step>/`, for
example `deploy/gcp/db/cloudsql.sh` and `deploy/gcp/db/aiven.sh`. `deploy/gcp/config.sh`
lists the interface every database option exports.

Every step MUST be idempotent: re-running it against an existing deployment updates it in place.

## 2. The image

All providers run the same image, built from `deploy/image/`. No provider-specific code goes in
the image. The image provides:

- PHP 8.3+ (built on `php:8.3-apache`) with `pdo_mysql`, `gd` (with WebP, required by
  `Assets::supportsWebp()` in `src/Support/Assets.php`), `exif` and `bcmath`.
- The document root at `public/`, with `mod_rewrite` and `.htaccess` enabled.
- Listening on `$PORT`.
- Writable paths for the web user: `storage/`, `public/storage/` and `public/assets/css/cache/`.
  The queue endpoint's rate-limit lock (`storage/queue-web-lock.txt`) is written here, so on a
  platform with a read-only root filesystem these paths MUST be mounted writable.

The platform MUST deliver runtime configuration as process environment variables. `Env::get()`
(`src/Core/Env.php`) reads `getenv()` first, and Apache under mod_php passes the container
environment through. The entrypoint's `.env` copy is only a fallback, for SAPIs that clear the
environment. The image MUST NOT contain a `.env` or any credentials file: the build context
excludes them (`deploy/image/.dockerignore`), and configuration is only ever injected at runtime.

## 3. Runtime environment

### 3.1 Database (`src/Database/DB.php`)

| Variable    | Required     | Notes                                                        |
|-------------|--------------|--------------------------------------------------------------|
| `DB_NAME`   | MUST         |                                                              |
| `DB_USER`   | MUST         |                                                              |
| `DB_PASS`   | MUST         | Restricted to `[a-zA-Z0-9_.-]`, so it passes safely through CLI env-var flags |
| `DB_SOCKET` | one of these | Unix socket path. When non-empty it takes precedence over host/port. Set it to empty when switching to TCP |
| `DB_HOST`   | one of these | Default `127.0.0.1`                                          |
| `DB_PORT`   | MAY          | Default `3306`                                               |
| `DB_SSL_CA` | MAY          | Path *inside the container* to a CA bundle. Enables verified TLS. The provider mounts the file (for example from a secret manager) |

### 3.2 Object storage (`src/Core/Storage/Storage.php`)

`STORAGE_DRIVER` MUST be `gcs` or `s3` in any multi-instance deployment. `local` writes to the
instance's own disk and loses uploads when an instance is replaced.

| Driver | Variables                                                                                   |
|--------|---------------------------------------------------------------------------------------------|
| `gcs`  | `GCS_BUCKET_NAME` (falls back to `GCS_BUCKET`); `GCS_PRIVATE_BUCKET_NAME` for files under `storage/private/`; `GCS_KEY_FILE` MAY be set, otherwise the platform's workload identity is used; `GCS_PREDEFINED_ACL` MAY be set |
| `s3`   | `AWS_S3_BUCKET`, `AWS_DEFAULT_REGION` (default `us-east-1`), `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` (`src/Core/Storage/AwsS3StorageDriver.php`) |

Files under `storage/private/` (backups, restore uploads) MUST NOT be stored where anyone can
read them by URL. Public media is served from a bucket readable by everyone, and a grant to
everyone can't be scoped to a prefix. That grant SHOULD allow opening a file but not listing the
bucket, which would reveal every tenant's files. With `gcs`, `GCS_PRIVATE_BUCKET_NAME` MUST name a separate
bucket with no public access; the driver routes private paths there and never sets object ACLs on
them. Unset, private files go in the media bucket with a per-object ACL, which a bucket with
uniform bucket-level access rejects, so every private write fails. Private files are served
through signed URLs. Without `GCS_KEY_FILE`, the driver signs them as the runtime service account
through the IAM Credentials API, so that account MUST hold `roles/iam.serviceAccountTokenCreator`
on itself.

The web service and jobs SHOULD run as a dedicated identity with access only to what the app uses:
reading, writing, listing and deleting objects in those two buckets, signing as itself, and its
database (on GCP, `deploy/gcp/runtime-account.sh`). A cloud's default identity often has far wider
access, which a hole in the site would inherit.

### 3.3 Application

| Variable                  | Required | Notes                                                        |
|---------------------------|----------|--------------------------------------------------------------|
| `ENVIRONMENT`             | MUST     | `production` in deployed environments. Defaults to `production` if unset |
| `BASE_URL`                | MUST     | Public base URL. Used by the seeders and to derive the fallback signing key |
| `APP_KEY`                 | SHOULD   | Signs image-variant URLs (`Assets.php`). If unset, the key is derived from DB credentials and `BASE_URL`, so it changes whenever they change and breaks variant URLs in pages already open. MUST stay the same across deploys |
| `QUEUE_TRIGGER_TOKEN`     | MUST     | See §4                                                       |
| `SCHEDULER_TRIGGER_TOKEN` | MUST     | See §4                                                       |
| `TRUSTED_PROXY_SECRET`    | SHOULD   | See §4.1. When unset, `X-Forwarded-Host` is trusted from anyone (`Security::resolveTrustedHost()`) |
| `TRUSTED_PROXY_HOPS`      | SHOULD   | Proxies in front of the app that append to `X-Forwarded-For` (Cloud Run: `1`). When `0`/unset, every visitor behind a proxy shares the proxy's IP for rate limiting (`Security::getClientIp()`) |
| `BENCHMARKING`            | MAY      | `true` turns on render timing; set it to `false` in production |
| `ADMIN_EMAIL`             | SHOULD   | Recipient for security audit reports; also applied to the admin account at seed time |
| `SMTP_HOST`, `SMTP_PORT`, `SMTP_SECURE`, `SMTP_USER`, `SMTP_PASS`, `SMTP_FROM_EMAIL`, `SMTP_FROM_NAME` | SHOULD | Without these, no mail is sent (password resets, health check reports). `SMTP_SECURE` is `tls` (STARTTLS) or `ssl` (implicit TLS, port 465); with `SMTP_USER` set, credentials are never sent to a remote server without TLS |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` | MAY | Google SSO |
| `AI_PROVIDER`, `GEMINI_API_KEY`, `GEMINI_MODEL`, `GEMINI_IMAGE_MODEL` | MAY | AI features. `AI_PROVIDER` defaults to `gemini`; models default to `gemini-3.8-flash` / `gemini-3.1-flash-image` |
| `SEARCH_DRIVER`           | MAY      | Default `database`                                           |
| `SECURITY_AUDIT_SCHEDULE` | MAY      | Default `daily`; per-site value in Admin → Security Settings |

Secrets a toolkit generates (`DB_PASS`, the trigger tokens, `TRUSTED_PROXY_SECRET`, `APP_KEY`)
MUST be saved between runs so a redeploy doesn't rotate them. The GCP toolkit saves them in
`.deploy/gcp.secrets.env` (gitignored, mode `600`), which MUST be excluded from the image build
context. In CI, where that file doesn't survive between runs, every one of these MUST be set as a
secured CI variable instead; otherwise each pipeline run generates new values.

## 4. Recurring triggers

There is no long-running worker. The scheduler calls into the web workload over HTTP:

| Trigger   | Request                                          | Auth                                                                 | Cadence     |
|-----------|--------------------------------------------------|----------------------------------------------------------------------|-------------|
| Queue     | `POST /api/v1/queue/process`                     | `X-Queue-Token` header matching `QUEUE_TRIGGER_TOKEN` (`?token=` is not accepted) | every 5 min |
| Scheduler | `POST /api/v1/queue/schedule`                    | `X-Scheduler-Token` header matching `SCHEDULER_TRIGGER_TOKEN` (`?token=` is not accepted) | every 5 min |

Sources: `src/Modules/Queue/Controllers/QueueApiController.php` and `SchedulerApiController.php`.
Both return `405` for anything other than `POST`, `403` for a bad token, `500` if the token isn't
configured, and `429` if called again within 5 seconds.

Timing:

- The queue endpoint processes pending jobs for up to **800 s** per call
  (`QueueManager::runPendingJobs()`).
- The web workload's request timeout MUST be **at least 900 s**. That matches QueueManager's 900 s
  stale-lock window, so a job killed by a timeout can be picked up again immediately.
- The scheduler's own deadline for the queue trigger MUST be **longer than 800 s and shorter than
  the request timeout**. The GCP toolkit uses 820 s. Many schedulers cancel the request when their
  deadline passes (Cloud Scheduler's default is 180 s), which would cut off the job in progress.

### 4.1 Tenant resolution for trigger calls

The app picks the tenant by exact match of the request host against `sites.domain`, before any
route runs. A trigger sent to a platform-generated URL (such as `*.run.app` or an ALB hostname)
matches no site and gets the site-not-found page. The queue itself is global: any one real
domain resolves it for every tenant. So each trigger MUST either:

- call a real site domain directly, or
- call the platform URL with `X-Forwarded-Host: <a real sites.domain>` and
  `X-Proxy-Secret: <TRUSTED_PROXY_SECRET>` (checked by `Security::isTrustedProxyRequest()`), or
- rely on the seeded default site's domain being the platform host itself. The seed job sets it
  from `BASE_URL`, so this holds only until that site is given a real domain.

The GCP toolkit relies on the third option by default and switches to the second when
`SCHEDULER_TARGET_DOMAIN` is set.

## 5. One-off jobs

These run the same image with a different command and the same environment as the web workload:

| Job     | Command        | When                                                                |
|---------|----------------|---------------------------------------------------------------------|
| Migrate | `php bin/migrate` | Every deploy, before traffic moves to the new version. Only applies migrations that haven't run yet |
| Seed    | `php bin/seed` | Only on request. `SEED_SITES` limits which sites it touches (`SeederRunner`). The seeded `admin` account is renamed to `ADMIN_USER` if set, its password comes from `ADMIN_PASS` (legacy name `ADMIN_PASSWORD` is also accepted) and its email from `ADMIN_EMAIL`, re-applied on every seed run (`src/Support/Seeder.php`) |

## 6. Project extensions

A host project (for example zero-mobsites) MUST NOT edit shared toolkit files. It provides:

- a settings file with its own values (names, region, domains): `.deploy/<provider>.env`, plain
  `KEY=value` lines, committed. Environment variables override it;
- extra environment variables for its own code, passed through the `EXTRA_ENV_VARS` hook
  (comma-separated `KEY=value` pairs);
- extra exclusions in `.deploy/dockerignore` (left out of the image) and, for toolkits that upload
  a build context, `.deploy/gcloudignore` (not uploaded), each appended to the shared rules;
- extra scripts alongside the toolkit, never patched into it.

It MUST also provide what the image and jobs expect from Core: `public/index.php` at the project
root, `bin/migrate` and `bin/seed` there (Core's own are the model), and a populated `vendor/`
before the build.
