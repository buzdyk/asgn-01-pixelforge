# Deploy to Laravel Cloud

One ordered checklist for the first deploy of the app to Laravel Cloud and for the production
Pixelforge key. Do the steps in order. Each step says what to click and what to paste.

This file holds no secret and no real value. A secret goes into the Cloud dashboard only: never
into git, a commit message, a PR or a chat.

The stack and the deploy target are [ADR 0001](adrs/0001-the-stack-and-the-deploy-target.md).
`tests/Feature/DeployDocTest.php` checks the env list of step 6 against the `env()` calls of
`config/`.

## 1. Laravel Cloud app

1. In Laravel Cloud, create a new app from the GitHub repo `buzdyk/asgn-01-pixelforge`.
2. Branch: `main`. Turn on push to deploy: each push to `main` deploys.
3. PHP version: 8.4.
4. Region: N. Virginia (`us-east-1`). Use one region for the whole app: the Postgres cluster of
   step 2 goes in the same region.

## 2. Postgres

1. Add a database: Serverless Postgres, version 19 (the default). Same region as the app.
2. Attach it to the environment of the app. Attaching it injects the `DB_*` variables (step 6).

Cloud offers Postgres 17, 18 and 19. The devcontainer runs `postgres:19` and ADR 0001 names no
major, so there is no difference to note.
([Cloud Postgres docs](https://laravel.com/cloud/docs/resources/databases/postgres.md))

## 3. Build and deploy commands

In the settings of the environment, replace the build commands with:

```sh
composer install --no-dev --optimize-autoloader
npm install --global pnpm@12
pnpm install --frozen-lockfile
pnpm run build
php artisan optimize
```

The second line installs pnpm, in case the build image lacks it. When the build log shows that
`pnpm` is already there, the line does no harm.

Deploy command (it runs on each deploy, before the new release goes live):

```sh
php artisan migrate --force
```

([Laravel deploy guide](https://laravel.com/cloud/docs/deploy-guides/laravel.md),
[environments](https://laravel.com/cloud/docs/environments.md))

## 4. Queue worker

On the app cluster, add a background process with this command:

```sh
php artisan queue:work database
```

It runs the jobs on the `database` connection (`QUEUE_CONNECTION=database`, step 6). Do not add a
Cloud managed queue: it sets `QUEUE_CONNECTION=cloud`.
([workers](https://laravel.com/cloud/docs/workers.md))

## 5. Scheduler

On the app cluster, turn on the Scheduler toggle. It runs `php artisan schedule:run` each minute.
([scheduled tasks](https://laravel.com/cloud/docs/scheduled-tasks.md))

## 6. Env vars

In the environment variables of the environment, set the keys of the "Set in Cloud" table. A
value is given only for a fixed literal that is not a secret: type it as shown. For any other
key, the table says where the value comes from.

### Set in Cloud

| Key | What it is | Where its value comes from |
| -- | -- | -- |
| `APP_NAME` | The name of the app, in the page title. | Type the name of the app. |
| `APP_ENV=production` | The environment. | The literal. |
| `APP_DEBUG=false` | No stack trace on an error page. | The literal. |
| `APP_KEY` | The encryption key of sessions and cookies. A secret. | Run `php artisan key:generate --show` locally and paste the output (`base64:...`) into Cloud. Never commit it. |
| `APP_URL` | The URL of the app. | Cloud injects it: the final https `*.laravel.cloud` URL. Do not type it in. |
| `DB_CONNECTION` | The database driver. | Attaching Postgres (step 2) injects it. Do not type it in. |
| `DB_HOST` | The Postgres host. | Attaching Postgres injects it. Do not type it in. |
| `DB_PORT` | The Postgres port. | Attaching Postgres injects it. Do not type it in. |
| `DB_DATABASE` | The database name. | Attaching Postgres injects it. Do not type it in. |
| `DB_USERNAME` | The database user. | Attaching Postgres injects it. Do not type it in. |
| `DB_PASSWORD` | The database password. A secret. | Attaching Postgres injects it. Do not type it in. |
| `QUEUE_CONNECTION=database` | Jobs go to the `jobs` table, for the worker of step 4. | The literal. |
| `CACHE_STORE=database` | The cache lives in the `cache` table. | The literal. |
| `SESSION_DRIVER=database` | Sessions live in the `sessions` table. | The literal. |
| `MAIL_MAILER=log` | No mailer: mail goes to the log (ASGN-60). | The literal. |
| `PIXELFORGE_DRIVER=http` | The real Pixelforge API, not the fake driver. | The literal. |
| `PIXELFORGE_API_KEY` | The production Pixelforge key. A secret. | The Pixelforge dashboard (step 8). |
| `PIXELFORGE_WEBHOOK_SECRET` | The `whsec_` secret that signs the webhooks. A secret. | The Pixelforge dashboard (step 8). |

Leave `PIXELFORGE_API_KEY` and `PIXELFORGE_WEBHOOK_SECRET` out for now: step 8 sets them.

<details>
<summary>Defaults kept: each other key that config reads. Do not set them.</summary>

- `APP_FAKER_LOCALE`
- `APP_FALLBACK_LOCALE`
- `APP_LOCALE`
- `APP_MAINTENANCE_DRIVER`
- `APP_MAINTENANCE_STORE`
- `APP_PREVIOUS_KEYS`
- `AUTH_GUARD`
- `AUTH_MODEL`
- `AUTH_PASSWORD_BROKER`
- `AUTH_PASSWORD_RESET_TOKEN_TABLE`
- `AUTH_PASSWORD_TIMEOUT`
- `AWS_ACCESS_KEY_ID`
- `AWS_BUCKET`
- `AWS_DEFAULT_REGION`
- `AWS_ENDPOINT`
- `AWS_SECRET_ACCESS_KEY`
- `AWS_URL`
- `AWS_USE_PATH_STYLE_ENDPOINT`
- `BEANSTALKD_QUEUE`
- `BEANSTALKD_QUEUE_HOST`
- `BEANSTALKD_QUEUE_RETRY_AFTER`
- `CACHE_PREFIX`
- `CACHE_STORAGE_DISK`
- `CACHE_STORAGE_PATH`
- `DB_CACHE_CONNECTION`
- `DB_CACHE_LOCK_CONNECTION`
- `DB_CACHE_LOCK_TABLE`
- `DB_CACHE_TABLE`
- `DB_CHARSET`
- `DB_COLLATION`
- `DB_QUEUE`
- `DB_QUEUE_CONNECTION`
- `DB_QUEUE_RETRY_AFTER`
- `DB_QUEUE_TABLE`
- `DB_SOCKET`
- `DB_SSLMODE`
- `DB_URL`
- `DYNAMODB_CACHE_TABLE`
- `DYNAMODB_ENDPOINT`
- `FILESYSTEM_DISK`
- `LOG_CHANNEL`
- `LOG_DAILY_DAYS`
- `LOG_DEPRECATIONS_CHANNEL`
- `LOG_DEPRECATIONS_TRACE`
- `LOG_LEVEL`
- `LOG_PAPERTRAIL_HANDLER`
- `LOG_SLACK_EMOJI`
- `LOG_SLACK_USERNAME`
- `LOG_SLACK_WEBHOOK_URL`
- `LOG_STACK`
- `LOG_STDERR_FORMATTER`
- `LOG_SYSLOG_FACILITY`
- `MAIL_EHLO_DOMAIN`
- `MAIL_FROM_ADDRESS`
- `MAIL_FROM_NAME`
- `MAIL_HOST`
- `MAIL_LOG_CHANNEL`
- `MAIL_PASSWORD`
- `MAIL_PORT`
- `MAIL_SCHEME`
- `MAIL_SENDMAIL_PATH`
- `MAIL_URL`
- `MAIL_USERNAME`
- `MEMCACHED_HOST`
- `MEMCACHED_PASSWORD`
- `MEMCACHED_PERSISTENT_ID`
- `MEMCACHED_PORT`
- `MEMCACHED_USERNAME`
- `MYSQL_ATTR_SSL_CA`
- `PAPERTRAIL_PORT`
- `PAPERTRAIL_URL`
- `PASSKEYS_USER_HANDLE_SECRET`
- `PIXELFORGE_BASE_URL`
- `POSTMARK_API_KEY`
- `QUEUE_FAILED_DRIVER`
- `REDIS_BACKOFF_ALGORITHM`
- `REDIS_BACKOFF_BASE`
- `REDIS_BACKOFF_CAP`
- `REDIS_CACHE_CONNECTION`
- `REDIS_CACHE_DB`
- `REDIS_CACHE_LOCK_CONNECTION`
- `REDIS_CLIENT`
- `REDIS_CLUSTER`
- `REDIS_DB`
- `REDIS_HOST`
- `REDIS_MAX_RETRIES`
- `REDIS_PASSWORD`
- `REDIS_PERSISTENT`
- `REDIS_PORT`
- `REDIS_PREFIX`
- `REDIS_QUEUE`
- `REDIS_QUEUE_CONNECTION`
- `REDIS_QUEUE_RETRY_AFTER`
- `REDIS_URL`
- `REDIS_USERNAME`
- `RESEND_API_KEY`
- `SESSION_CONNECTION`
- `SESSION_COOKIE`
- `SESSION_DOMAIN`
- `SESSION_ENCRYPT`
- `SESSION_EXPIRE_ON_CLOSE`
- `SESSION_HTTP_ONLY`
- `SESSION_LIFETIME`
- `SESSION_PARTITIONED_COOKIE`
- `SESSION_PATH`
- `SESSION_SAME_SITE`
- `SESSION_SECURE_COOKIE`
- `SESSION_STORE`
- `SESSION_TABLE`
- `SLACK_BOT_USER_DEFAULT_CHANNEL`
- `SLACK_BOT_USER_OAUTH_TOKEN`
- `SQS_PREFIX`
- `SQS_QUEUE`
- `SQS_SUFFIX`

</details>

## 7. First deploy

Click Deploy and wait for the deploy to succeed. Cloud assigns the `*.laravel.cloud` domain after
the first deploy that succeeds: that URL is `APP_URL`.

## 8. Pixelforge

1. In the Pixelforge dashboard, create a key of its own named "production". Never use the local
   key.
2. Add a webhook endpoint with the URL `<APP_URL>/webhooks/pixelforge`: the final https URL of
   step 7, with no redirect. Pixelforge does not follow redirects.
3. In Cloud, paste the key into `PIXELFORGE_API_KEY` and the `whsec_` secret of the endpoint into
   `PIXELFORGE_WEBHOOK_SECRET`.
4. Redeploy, so that the app reads the two new values.

## 9. After the deploy

1. In the deploy log, check that `php artisan migrate --force` ran and succeeded.
2. In the Commands console of the environment, create the two logins (ASGN-34):
   - `php artisan app:create-user <email> --admin`: the admin login.
   - `php artisan app:create-user <email>`: the demo login.

   The command prints each password. The passwords go in the application form, not in the repo.
3. Run the smoke check from a checkout:

   ```sh
   scripts/smoke <APP_URL>
   ```

   It prints `PASS home 200`, `PASS webhook 400` and the webhook URL to paste into Pixelforge, and
   exits 0. A `FAIL` line names the status and a hint.
4. In the Pixelforge dashboard, click "Send test event" on the webhook endpoint. Expect 200.
5. Log in with the demo login and run one real generation. Check that it is charged once
   (ASGN-33).
