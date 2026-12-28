# Deploying cthm-hotel for free

Three free services, one for each part:

| Part | Service | Files in the repo |
|---|---|---|
| Database | Supabase (PostgreSQL) | none |
| API (`hotel/`) | Render, free Docker web service | `render.yaml`, `hotel/Dockerfile`, `hotel/docker/start.sh`, `hotel/.dockerignore` |
| Front end (`fe/`) | Vercel | `fe/vercel.json` |

Never commit any password, key or connection string. Enter them in each service's dashboard.

## 1. Database on Supabase

1. Create a Supabase project, choosing the region closest to the users (for example Southeast Asia, Singapore). Keep the database password somewhere safe.
2. Click **Connect** and copy the **Session pooler** connection string. It looks like:
   ```
   postgresql://postgres.<project-ref>:<password>@aws-0-<region>.pooler.supabase.com:5432/postgres
   ```
   This is `DB_URL`. Do not use the other two:
   - **Direct connection** (`db.<ref>.supabase.co`) is IPv6 only, and Render cannot reach it.
   - **Transaction pooler** (port 6543) breaks the prepared statements Laravel uses.
3. **Turn off the Data API.** Supabase publishes every table in the `public` schema through its own REST API, and the app's tables have no row-level security. The app does not use that API, so switch it off: **Project Settings > Data API**, and disable it (or remove `public` from the exposed schemas).

### First data

A fresh database has tables but no admin user, no property and no roles, and no seeder creates them. You can fill it in either of two ways:

- **Copy your local database** (the simplest way). This only reads from the local database:
  ```
  pg_dump --no-owner --no-acl --schema=public -Fc -d <local database> -f cthm.dump
  pg_restore --no-owner --no-acl -d "<Supabase DB_URL>" cthm.dump
  ```
  Run it before the first deploy. If the API has already started, it has made empty tables; add `--clean --if-exists` to `pg_restore`. Notices about Supabase's own schemas and extensions can be ignored.
- **Start empty**: create the admin user, the property and the roles locally with `php artisan tinker` against the Supabase `DB_URL`. Then, if you want demo data, run `php artisan db:seed --class=HospitalitySampleDataSeeder`.

**Sample staff accounts all use the password `password`.** On a public URL anyone could log in with them. Change their passwords, or remove them with `php artisan sample-data:remove`, before you share the link.

## 2. API on Render

1. Push the repo to GitHub.
2. In Render, choose **New > Blueprint** and pick the repo. Render reads `render.yaml`.
3. Fill in the values marked `sync: false`:
   - `APP_KEY`: the output of `php artisan key:generate --show` (run locally)
   - `APP_URL`: the service URL, for example `https://cthm-hotel-api.onrender.com`
   - `DB_URL`: the Supabase Session pooler string
4. Deploy. On each start the container caches config and routes, starts Apache, then runs `php artisan migrate --force`. Apache starts first so Render finds the open port before its scan times out; if a migration fails, the container stops and the error is in the logs.
5. Check `https://<api>/up` (health) and `https://<api>/api/health` ("API is running").

The free plan sleeps after about 15 minutes with no requests. The next request then takes 30 to 60 seconds. It also has no shell, so run one-off artisan commands locally against the Supabase `DB_URL`.

## 3. Front end on Vercel

1. **Add New > Project**, then import the repo.
2. Settings:
   - Root Directory: `fe`
   - Framework, build command and output directory come from `fe/vercel.json` (Vite, `npm run build`, `dist`)
   - Environment variable `VITE_API_URL` = `https://<api>/api`
3. Deploy. The rewrite in `fe/vercel.json` sends every path to `index.html`, so refreshing a page such as `/front-desk/bookings` works.

`VITE_API_URL` is read when the app is built. If you change it, redeploy.

## Production environment checklist

| Variable | Value | Where |
|---|---|---|
| `APP_ENV` | `production` | render.yaml |
| `APP_DEBUG` | `false` (true shows stack traces to anyone) | render.yaml |
| `APP_KEY` | generated, secret | Render dashboard |
| `APP_URL` | the API's https URL | Render dashboard |
| `DB_CONNECTION` | `pgsql` | render.yaml |
| `DB_URL` | Supabase Session pooler string, secret | Render dashboard |
| `DB_SSLMODE` | `require` | render.yaml |
| `LOG_CHANNEL` | `stderr` (shows in Render's logs) | render.yaml |
| `QUEUE_CONNECTION` | `sync` (no worker on the free plan) | render.yaml |
| `VITE_API_URL` | `https://<api>/api` | Vercel |

## Limits to know

- **Supabase pauses a free project after a week with no activity.** Restore it from the dashboard. Using the app keeps it awake.
- **Uploaded files are lost** when the Render service redeploys or restarts (the disk is not kept). Anything stored with `Storage` needs object storage, such as Supabase Storage through its S3 interface, before it can be relied on.
- **No scheduler and no queue worker.** Night audit is run by hand from End of Day.
- **Anyone can register.** `POST /api/auth/register` is open. A new account has no permissions or property, so it can do nothing until an admin gives it a role.
- **CORS**: Laravel's default allows any origin on `api/*`. To allow only the Vercel site, publish `config/cors.php` (`php artisan config:publish cors`) and set `allowed_origins`.
