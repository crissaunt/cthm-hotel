# Deploying cthm-hotel for free

Three free services, one for each part:

| Part | Service | Files in the repo |
|---|---|---|
| Database | Neon (PostgreSQL) | none |
| API (`hotel/`) | Render, free Docker web service | `render.yaml`, `hotel/Dockerfile`, `hotel/docker/start.sh`, `hotel/.dockerignore` |
| Front end (`fe/`) | Cloudflare Pages (Netlify works the same way) | `fe/public/_redirects` |

Never commit any password, key or connection string. Enter them in each service's dashboard.

## 1. Database on Neon

1. Create a Neon project, choosing the region closest to the users (for example Singapore).
2. Copy the connection string. It looks like `postgresql://user:pass@ep-xxx.ap-southeast-1.aws.neon.tech/neondb?sslmode=require`. This is `DB_URL`.

### First data

A fresh database has tables but no admin user, no property and no roles, and no seeder creates them. You can fill it in either of two ways:

- **Copy your local database** (the simplest way). This only reads from the local database:
  ```
  pg_dump --no-owner --no-acl -Fc -d <local database> -f cthm.dump
  pg_restore --no-owner --no-acl -d "<Neon DB_URL>" cthm.dump
  ```
  Run it before the first deploy. If the API has already started, it has made empty tables; add `--clean --if-exists` to `pg_restore`.
- **Start empty**: create the admin user, the property and the roles locally with `php artisan tinker` against the Neon `DB_URL`. Then, if you want demo data, run `php artisan db:seed --class=HospitalitySampleDataSeeder`.

**Sample staff accounts all use the password `password`.** On a public URL anyone could log in with them. Change their passwords, or remove them with `php artisan sample-data:remove`, before you share the link.

## 2. API on Render

1. Push the repo to GitHub.
2. In Render, choose **New > Blueprint** and pick the repo. Render reads `render.yaml`.
3. Fill in the values marked `sync: false`:
   - `APP_KEY`: the output of `php artisan key:generate --show` (run locally)
   - `APP_URL`: the service URL, for example `https://cthm-hotel-api.onrender.com`
   - `DB_URL`: the Neon connection string
4. Deploy. On each start the container caches config and routes and runs `php artisan migrate --force`.
5. Check `https://<api>/up` (health) and `https://<api>/api` ("API is running").

The free plan sleeps after about 15 minutes with no requests. The next request then takes 30 to 60 seconds. It also has no shell, so run one-off artisan commands locally against the Neon `DB_URL`.

## 3. Front end on Cloudflare Pages

1. **Workers & Pages > Create > Pages > Connect to Git**, then pick the repo.
2. Settings:
   - Root directory: `fe`
   - Build command: `npm run build`
   - Output directory: `dist`
   - Environment variable `VITE_API_URL` = `https://<api>/api`
3. Deploy. `fe/public/_redirects` sends every path to `index.html`, so refreshing a page such as `/front-desk/bookings` works.

`VITE_API_URL` is read when the app is built. If you change it, deploy again.

## Production environment checklist

| Variable | Value | Where |
|---|---|---|
| `APP_ENV` | `production` | render.yaml |
| `APP_DEBUG` | `false` (true shows stack traces to anyone) | render.yaml |
| `APP_KEY` | generated, secret | Render dashboard |
| `APP_URL` | the API's https URL | Render dashboard |
| `DB_CONNECTION` | `pgsql` | render.yaml |
| `DB_URL` | the Neon connection string, secret | Render dashboard |
| `DB_SSLMODE` | `require` | render.yaml |
| `LOG_CHANNEL` | `stderr` (shows in Render's logs) | render.yaml |
| `QUEUE_CONNECTION` | `sync` (no worker on the free plan) | render.yaml |
| `CACHE_STORE` | `failover` (Redis, then the database when Redis is away) | render.yaml |
| `REDIS_URL` | the internal address of the Render Key Value instance `cthm-hotel-cache` | Render dashboard |
| `PAGE_CACHE_SECONDS` | `60`; `0` turns off keeping page answers | render.yaml |
| `DB_PERSISTENT` | `true`: keeps database connections open between requests | Dockerfile |
| `VITE_API_URL` | `https://<api>/api` | Cloudflare Pages |

## Limits to know

- **Uploaded files are lost** when the service redeploys or restarts (the disk is not kept). Anything stored with `Storage` needs object storage such as Cloudflare R2 before it can be relied on.
- **No scheduler and no queue worker.** Night audit is run by hand from End of Day.
- **Anyone can register.** `POST /api/auth/register` is open. A new account has no permissions or property, so it can do nothing until an admin gives it a role.
- **CORS**: Laravel's default allows any origin on `api/*`. To allow only the Pages site, publish `config/cors.php` (`php artisan config:publish cors`) and set `allowed_origins`.
- Neon's free database pauses when idle and wakes on the first query, which adds a second or two.
