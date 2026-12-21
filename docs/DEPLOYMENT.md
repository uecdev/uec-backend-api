# UEC Backend — Installation, Configuration & Deployment

**Audience:** the engineer installing and operating the platform.

## 1. Topology

| Environment | API | Admin dashboard |
|---|---|---|
| Production | `https://uecapi.iterationplus.com` | `https://uecapp.iterationplus.com` |
| Development | `http://localhost:8000` (UEC_SURFACE=all serves both) | same host, `/login` |

Both surfaces run the **same repository** with different `.env` files and share one PostgreSQL database, one Redis and one Cloudinary account (all media; `UEC_PRIVATE_DISK=cloudinary` and the same `CLOUDINARY_*` values on both hosts). The API host also runs the queue workers and the scheduler. They can be one server with two Nginx vhosts, or two servers.

## 2. Server requirements
- Ubuntu 22.04/24.04 LTS (or equivalent), Nginx, PHP-FPM **8.5+** with extensions: `pdo_pgsql`, `pgsql`, `mbstring`, `intl`, `gd`, `bcmath`, `zip`, `sodium`, `curl`, `openssl`, `fileinfo`, `exif` (+ `redis` optional).
- Composer 2, Node.js 22 (admin build only), Git.
- PostgreSQL **15+** (managed service recommended); the `pg_trgm` extension must be available (the migration creates it).
- Redis **7** with AOF persistence.
- Supervisor; cron.
- Sizing to start: API 2 vCPU / 4 GB, admin 1 vCPU / 2 GB, PostgreSQL 2 vCPU / 4 GB.

## 3. DNS & TLS
| Record | Type | Value |
|---|---|---|
| `api` | A / AAAA (or CNAME to the load balancer) | API server IP |
| `app` | A / AAAA | Admin server IP |

TLS uses Let's Encrypt: `sudo certbot --nginx -d uecapi.iterationplus.com` and `-d uecapp.iterationplus.com` (auto-renewal via the certbot timer). Behind a load balancer or Cloudflare, terminate TLS there and set `TRUSTED_PROXIES`.

Mail DNS: verify the sending domain in **both** Resend and ZeptoMail and add the SPF, DKIM (and Resend's bounce MX) records each shows, plus one DMARC record. Fallback emails only land if ZeptoMail is verified too.

## 4. Environment configuration
Start from `.env.example`. The table lists the values that **must differ** per surface; everything else is shared (same DB, Redis, `APP_KEY`, integration keys).

| Variable | API (`api.`) | Admin (`app.`) |
|---|---|---|
| `UEC_SURFACE` | `api` | `admin` |
| `APP_URL` | `https://uecapi.iterationplus.com` | `https://uecapp.iterationplus.com` |
| `UEC_API_URL` | `https://uecapi.iterationplus.com` | `https://uecapi.iterationplus.com` |
| `UEC_ADMIN_URL` | `https://uecapp.iterationplus.com` | `https://uecapp.iterationplus.com` |
| `SESSION_DOMAIN` | (unused) | `uecapp.iterationplus.com` |
| `UEC_CORS_ALLOWED_ORIGINS` | `https://uecapp.iterationplus.com` (+ any approved web clients) | (unused) |

**Mandatory for production:** `APP_ENV=production`, `APP_DEBUG=false` (`deploy.sh` refuses otherwise), `APP_KEY` identical on both, `LOG_LEVEL=warning`, `SESSION_SECURE_COOKIE=true`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `SESSION_DRIVER=redis`, `MAIL_MAILER=failover` (Resend, then ZeptoMail) with `RESEND_API_KEY`, `RESEND_WEBHOOK_SECRET` and `ZEPTOMAIL_TOKEN` set on the **API** host (it sends the queued email and receives the webhook). Push needs `FIREBASE_PROJECT_ID` plus the service-account key at `shared/storage/credentials/firebase.json` (`chmod 640`, owner `deploy`, group `www-data`; `FIREBASE_CREDENTIALS` left empty) or `FIREBASE_CREDENTIALS_BASE64`, on the **API** host and on the **admin** host (for the *Send test push* button); the queue workers on the API host do the sending.

Full variable reference: `.env.example` (grouped and commented) and [INTEGRATIONS.md](INTEGRATIONS.md) for provider keys.

## 5. First-time installation
```bash
# On each host, as the deploy user
sudo mkdir -p /var/www/apps/uec/api/shared /var/www/apps/uec/admin/shared /var/log/uec
sudo chown -R deploy:www-data /var/www/apps/uec /var/log/uec
sudo mkdir -p /var/www/apps/uec/api/shared/storage /var/www/apps/uec/admin/shared/storage
sudo setfacl -R -m u:www-data:rwX,u:deploy:rwX -m d:u:www-data:rwX,d:u:deploy:rwX \
  /var/www/apps/uec/api/shared/storage /var/www/apps/uec/admin/shared/storage   # both users write logs/cache
echo 'deploy ALL=NOPASSWD: /usr/bin/systemctl reload php8.5-fpm' | sudo tee /etc/sudoers.d/uec-deploy

# The server pulls code over SSH: as `deploy`, `ssh-keygen -t ed25519`, add the public key to
# GitHub → repo → Settings → Deploy keys (read-only), then `ssh -T git@github.com` once.

# Database (once)
sudo -u postgres psql -c "CREATE ROLE uec_api LOGIN PASSWORD '…';"
sudo -u postgres psql -c "CREATE DATABASE uec_api OWNER uec_api;"
sudo -u postgres psql -d uec_api -c "CREATE EXTENSION IF NOT EXISTS pg_trgm;"   # if the app role cannot create extensions

# Environment
cp .env.example /var/www/apps/uec/api/shared/.env      # edit: UEC_SURFACE=api …
cp .env.example /var/www/apps/uec/admin/shared/.env    # edit: UEC_SURFACE=admin …
php artisan key:generate --show                    # paste the SAME key into both .env files

# First release (runs migrations + seeds roles/plans/categories on the API surface)
bash deploy/deploy.sh api   main
bash deploy/deploy.sh admin main

# First administrator
cd /var/www/apps/uec/api/current && php artisan uec:admin:create --email=you@uec.org.ng --name="Your Name"

# Bible text (the app's Bible shows "not found" until this runs). KJV is public domain; other versions need a licence.
curl -fsSL -o /tmp/en_kjv.json https://raw.githubusercontent.com/thiagobodruk/bible/master/json/en_kjv.json
php artisan uec:bible:import KJV /tmp/en_kjv.json --name="King James Version" --licence="Public domain"   # 31,102 verses
rm /tmp/en_kjv.json

# Web server, workers, scheduler
sudo cp deploy/nginx/uecapi.iterationplus.com.conf /etc/nginx/sites-available/ && sudo ln -s ../sites-available/uecapi.iterationplus.com.conf /etc/nginx/sites-enabled/
sudo cp deploy/nginx/uecapp.iterationplus.com.conf /etc/nginx/sites-available/ && sudo ln -s ../sites-available/uecapp.iterationplus.com.conf /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
sudo cp deploy/supervisor/uec-workers.conf /etc/supervisor/conf.d/ && sudo supervisorctl reread && sudo supervisorctl update
sudo cp deploy/cron/uec-scheduler /etc/cron.d/uec-scheduler
```
Then on the dashboard: **Mobile app** (donation URL, versions, store URLs, providers), **Plans** (sync Paystack plans), **Integrations** (run every live test), **Pages** (About, Anthem, Doctrine, Terms, Privacy).

PHP-FPM: `upload_max_filesize = 60M`, `post_max_size = 64M`, `memory_limit = 256M`, `expose_php = Off`, opcache enabled (`opcache.validate_timestamps=0` in production; `deploy.sh` reloads FPM).

## 6. Queue workers & scheduler
- Supervisor runs three general workers (`otp,webhooks,notifications,default`, in priority order) plus one dedicated push worker (`deploy/supervisor/uec-workers.conf`). `deploy.sh` calls `queue:restart` after each API release.
- cron calls `schedule:run` every minute (`deploy/cron/uec-scheduler`). Tasks: heartbeat, scheduled pushes and reminders, renewals (15 min), lifecycle (hourly), pruning (daily). All use `onOneServer()`.
- Health: **Dashboard → Operations** shows queue backlog, failed jobs (retry/delete), webhook events (reprocess) and the scheduler heartbeat.

## 7. CI/CD (GitHub Actions)
| Workflow | Trigger | What it does |
|---|---|---|
| `ci.yml` | PRs, and as the reusable test gate of `deploy.yml` | Composer install → Pint `--test` → secret scan → PHPUnit on PostgreSQL 17 + Redis 7 services; `npm ci` → `tsc --noEmit` → `vite build` |
| `deploy.yml` | push to `main` → **production**; manual dispatch (surface, deploy/rollback) | Runs CI first, then SSHes to each host and runs `deploy/deploy.sh` with the exact commit SHA for **api** then **admin** (one at a time, API first because it owns migrations; a failed API release stops the admin one). There is no staging environment: test locally before pushing to `main`. Adding required reviewers to the `production` GitHub environment makes every push wait for approval. |

GitHub settings (Settings → Environments → **production**, or repository-level). The names must match exactly; the deploy job stops with a "Missing …" error naming any that are empty.

| Name | Kind | Value |
|---|---|---|
| `DEPLOY_SSH_KEY` | secret | Private key (whole file, including the `BEGIN`/`END` lines) whose public half is in the deploy user's `~/.ssh/authorized_keys` |
| `DEPLOY_KNOWN_HOSTS` | secret or variable | Output of `ssh-keyscan -H <api host> <admin host>` |
| `DEPLOY_USER` | secret or variable | `deploy` |
| `API_HOST` / `ADMIN_HOST` | secret or variable | Server IP or hostname for each surface (the same value if both run on one VPS) |
| `DEPLOY_REPO` | optional | Clone URL the server uses; defaults to `git@github.com:uecdev/uec-backend-api.git` |

Application secrets stay in each host's `shared/.env` and are never stored in GitHub.

`deploy/deploy.sh` (zero downtime):
1. Validates `shared/.env` (surface matches, `APP_DEBUG=false`).
2. Fetches the commit (shallow) into `releases/<timestamp>`.
3. Links the shared `storage/` and `.env`, so uploads and logs persist across releases.
4. Runs `composer install --no-dev -o`; on the admin surface also `npm ci && npm run typecheck && npm run build`.
5. On the API surface: `migrate --force` and the idempotent seeders.
6. `php artisan optimize` (config, routes, views, events).
7. Atomic symlink switch, then FPM reload and `queue:restart`.
8. `/up` health check through **this server's** nginx: the `APP_URL` host is pinned to 127.0.0.1 (no public DNS needed, certificate not verified), 5 attempts. nginx's `server_name` must equal the `APP_URL` host; set `UEC_HEALTH_URL` in `shared/.env` to check a different URL. On failure it switches back to the previous release, deletes the failed one and exits non-zero (migrations stay applied — they are additive); on a first release there is nothing to switch back to, so it stays in place. On success it prunes to 5 releases.

## 8. Rollback
- **Code:** `bash deploy/rollback.sh api` (or `admin`), or run the Deploy workflow with `action: rollback`. This switches `current` to the previous release and re-caches.
- **Database:** all migrations are additive, so older code runs against the newer schema. A release that needs a destructive change must ship as expand → migrate data → contract across two releases. Restore from the pre-deploy snapshot (§9) only as a last resort.

## 9. Backups & recovery
| Asset | Method | Frequency / retention |
|---|---|---|
| PostgreSQL | Managed automated backups with point-in-time recovery (or `pg_dump -Fc` to S3 via cron) + a snapshot before each production deploy | daily, 30 days; PITR 7 days |
| Cloudinary media | Cloudinary keeps the assets; enable *Backup* (Settings → Upload) on paid plans for versioned copies | continuous |
| Redis | AOF persistence. Contents are reconstructible (cache) or short-lived (OTP, queue), so it isn't a backup target. | — |
| `shared/.env` | Secrets manager / encrypted vault copy | on change |

**Restore drill (quarterly):** restore the latest dump into a scratch database, point a staging API at it, run `php artisan migrate:status` and the smoke checks in [TESTING.md](TESTING.md#5-post-deploy-smoke-checks).

## 10. Logs & monitoring
- App logs: `shared/storage/logs/laravel-YYYY-MM-DD.log` (daily, 30 days); workers: `/var/log/uec/worker*.log`; Nginx per vhost.
- Point an uptime monitor at `https://api.<domain>/up` and `https://app.<domain>/up` (200 = database + cache OK, 503 otherwise).
- Error tracking (Sentry or Crashlytics) is **[CONFIRM]**. When chosen, add the SDK and a log channel and set the DSN in `.env`.

## 11. Local development
```bash
composer install && npm install
cp .env.example .env   # set UEC_SURFACE=all, APP_ENV=local, APP_DEBUG=true, MAIL_MAILER=log, DB_* , UEC_PRIVATE_DISK=local
php artisan key:generate
php artisan migrate --seed
php artisan uec:admin:create --email=admin@uec.local --name="Local Admin"
npm run dev                 # or npm run build
php artisan serve           # API at /api/v1, dashboard at /login
php artisan queue:work redis --queue=otp,webhooks,notifications,default
php artisan schedule:work
```
With `MAIL_MAILER=log`, OTP emails are written to `storage/logs`. WhatsApp OTPs are skipped (and logged) when WhatsApp is not configured in `local`.

## 12. Sample content in production
For a demo before launch you can load the sample hymns, Daily Delight readings, Sunday School manual, events, branches and doctrine page from `docs/UEC-Designs`. In production the command adds **content only**: it creates no sample account and no placeholder about, anthem, terms or privacy pages. Real users see this content until you remove it.

```bash
cd /var/www/apps/uec/api/current
php artisan uec:sample:seed --allow-production      # asks for confirmation; --force skips it
```

**Remove it before the real content goes in.** Hymn numbers, reading dates and lesson numbers are unique, so the sample rows block imports of the real hymnal, devotional and manual:

```bash
php artisan uec:sample:remove --dry-run             # shows what would go and what is kept
php artisan uec:sample:remove                       # asks for confirmation; --force skips it
```

- **Only sample rows are deleted.** The command removes just the rows the seeder recorded in `sample_records`. It never touches content that existed before seeding or was added later.
- **Edited rows are kept.** A sample row the content team edited after seeding stays, because it may be real content now. Add `--include-edited` to remove those too.
- **Filled containers are kept.** An edition or manual stays while it still holds real readings or lessons.
- **Members' data is tidied.** Removed hymns and lessons disappear from members' favourites and programs. Programs get a new `updated_at`, so devices pick up the change.
- **Both actions are audited** as `sample_content.seeded` and `sample_content.removed`, and the caches are refreshed.

Run these on the **API** server only. Both surfaces share one database, so there is no need to repeat them on the admin server.
