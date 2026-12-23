# FansAPI profile refresh service

Laravel 13 retrieves public OnlyFans profiles through [FansAPI](https://docs.fansapi.com/api-reference/public-profiles/get-profile-details). PostgreSQL stores the full profile and refresh state. Redis carries jobs, Horizon runs workers, and Scout uses the database driver.

## 1. Start a fresh checkout

Install Docker with Compose v2. From the directory containing `artisan`, create the local configuration once. Keep an existing `.env` and application key.

```sh
cp -n .env.example .env
docker compose build
docker compose up -d postgres redis
docker compose exec postgres pg_isready -U postgres
docker compose run --rm --no-deps app composer install --no-interaction
docker compose run --rm --no-deps app php artisan key:generate --no-interaction
docker compose up -d app
```

Wait for PostgreSQL to report that it accepts connections before continuing. Composer installs into the mounted checkout. PHP 8.5 runs inside Docker. The CLI runs without a frontend build. Skip key generation if APP_KEY already has a value.

For an older .env, check DB_CONNECTION=pgsql, DB_HOST=postgres, DB_PORT=5432, REDIS_HOST=redis and QUEUE_CONNECTION=redis. Use the existing database credentials for an initialized volume.

## 2. Apply migrations

```sh
docker compose exec app php artisan migrate --no-interaction
docker compose exec app php artisan migrate:status
```

Both profile migrations should show Ran. The second allows placeholders before an external ID is known and adds the pending refresh token. Avoid `make fresh` on an existing installation because it removes volumes.

## 3. Configure FansAPI and start workers

After migration, open the local `.env` beside `artisan` and set the following entry to your FansAPI key. Use the key alone without a Bearer prefix.

```dotenv
FANSAPI_KEY=replace_with_your_key
```

Keep the real value out of .env.example, logs, Git and submission archives. Run these commands after initial setup and whenever the key changes.

```sh
docker compose exec app php artisan config:clear
docker compose up -d queue scheduler
docker compose restart queue scheduler
docker compose exec app php artisan horizon:status
docker compose exec app php artisan schedule:list
```

## 4. Retrieve and verify a profile

A live request can consume API credits. The command queues work. Check the stored result after the worker finishes.

```sh
docker compose exec app php artisan profiles:refresh madison420ivy --force
docker compose logs --tail=15 queue
docker compose exec postgres sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SELECT username, external_id, likes, last_attempt_at, last_success_at, failure_reason, next_refresh_at FROM profiles;"'
```

Confirm last_success_at advanced, failure_reason is empty and likes matches the returned profile. Above 100,000 likes the refresh interval is 24 hours. Otherwise it is 72 hours. The scheduler checks every minute. Force skips the due date while respecting an active claim.

The local live run on 22 December 2026 returned ID 5140520, 617,483 likes and 89 profile fields. Horizon completed in 941 ms. A later live refresh saved 617,484 likes, matching both upstream count fields, cleared the claim and scheduled the next refresh exactly 24 hours later.

### Access the profile queue and Horizon dashboard

With the app and Horizon running, use Node.js 22.12+ and npm on the host.

```sh
npm ci
npm run typecheck
npm run build
```

With `APP_ENV=local`, open these pages in your browser after the build finishes.

| Page | Default Docker URL | What to check |
|---|---|---|
| Profile queue | [http://localhost:8000/](http://localhost:8000/) | Submit profiles and follow **Recent activity** for results. |
| Horizon dashboard | [http://localhost:8000/horizon](http://localhost:8000/horizon) | Check worker status, then inspect **Pending Jobs**, **Completed Jobs** or **Failed Jobs**. |

If you changed `APP_HTTP_PORT`, replace `8000` in both links. Horizon uses the same web server as the UI. If jobs stay pending, check `docker compose exec app php artisan horizon:status` and start the worker with `docker compose up -d queue` if needed.

Submit up to ten usernames, @handles or OnlyFans profile URLs, separated by commas or whitespace. Each submission requests a forced refresh and may use API credits. Duplicate pending work is skipped. Retry a failed profile only after addressing the cause. The page is intended for a trusted local machine and has no login. Keep it off public networks.

TanStack Query polls the latest 50 profiles in this browser session every two seconds during active work and every 15 seconds otherwise. Laravel emits `ProfileRefreshFinished` after a committed result. The UI emits `profile:finished` on the window when it observes a watched profile finish. This reports the latest database state and can miss intermediate transitions. No WebSocket service is required.

## 5. Reproduce the incident locally

Run with Horizon active and APP_ENV=local. The first command uses two workers on a shared FIFO queue. The second reserves one worker per account. Both use real Redis jobs and PostgreSQL writes with a simulated upstream. Each run leaves unique incident: rows for inspection. The scheduler excludes these rows.

```sh
docker compose exec app php artisan horizon:supervisors
docker compose exec app php artisan incident:simulate --count=4 --shared --wait
docker compose exec app php artisan incident:simulate --count=4 --wait
```

Four A profiles enter first. Each waits 300 ms and gets HTTP 429 without Retry-After, then succeeds on retry after 3–7 seconds of randomized delay plus queue latency. Four B profiles always receive valid responses. A successful refresh requires revision 11, 121,000 likes, a success timestamp and a cleared token.

| Workers | Success A / B | Attempts | Attempts/success | First B | Max initial wait | Peak oldest age | Total |
|---|---|---:|---:|---:|---:|---:|---:|
| Shared | 4/4 each | 12 | 1.50 | 0.997 s | 0.794 s | 9 s | 9.193 s |
| Isolated | 4/4 each | 12 | 1.50 | 0.252 s | 1.082 s | 9 s | 9.717 s |

Runs `tmlneybcfz` and `urnacvh55p` each ended with zero failed or outstanding rows. Isolation gave B earlier access while A had one worker. Overall completion took slightly longer. These are single runs with randomized delays. Only the simulated accounts have dedicated queues.

The command polls about every 100 ms. Oldest age uses the original creation timestamp of the Redis ready queue head in whole seconds. A retry can already be several seconds old when it re-enters that queue. Initial wait ends at first execution. PHP peak allocation sampled at simulated fetch entry was 36.5 MiB in each run. This includes earlier work in the same process and excludes other workers.

## 6. Test and stop

```sh
docker compose exec app php artisan test --compact
docker compose down
```

Tests use in-memory SQLite and simulated HTTP responses. No live key is required for tests. Stopping with Compose preserves named volumes.

## 7. Failure and recovery

Run `docker compose exec app php artisan test --compact --filter=IncidentReproductionTest` to demonstrate the broken lookup without changing live rows. The old handler read only top-level likes and advanced the success time on every response. The reproduction starts with 120,000 valid likes.

| Input | Broken result | Current behavior |
|---|---|---|
| Revision 10 | 120,000 | Accept 120,000 |
| Nested revision 11 | 0 | Accept 121,000 |
| 429 without Retry-After or empty 500 | 0, false success | Preserve data and retry |
| Missing likes | 0, false success | Preserve data and suspend |
| Explicit zero, revision 12 | 0 | Accept 0 |
| Revision 10 arriving last | 120,000 | Reject stale write |

Live responses use reactedCount or favoritedCount and lack the exercise revision. We validate identity and store the profile without billing metadata. Row locks and unique keys protect claims. A worker checks ownership before fetching and again before writing. Replaying a committed job makes no second HTTP request in the test. This simulates lost acknowledgment without killing a worker. A crash before commit can still repeat a fetch.

HTTP connect/request limits are 3/10 seconds. A 20-second job timeout fits inside the local 25-second Horizon timeout. The 45-second shared execution lock normally expires before Redis redelivery at 60 seconds. Workers must share an atomic cache. The scheduler reuses tokens for suspected lost jobs after 15 minutes and considers the oldest waiting job. Queue age cannot prove a particular job disappeared.

429, 408, connection errors and 5xx get up to five attempts with exponential delay and 1–5 seconds of jitter. Numeric Retry-After is a minimum. We store retry deadlines to block early duplicates. Exhausted temporary failures become due again after 15 minutes. Other HTTP errors, missing credentials and invalid payloads suspend automatic refresh. Investigate failure_reason, correct the cause and use --force to resume. Check last_success_at separately from last_attempt_at and Horizon completion counts.

The local suite passed 31 tests and 200 assertions, including concurrent delivery, delayed retries, exhausted attempts, duplicate scheduling and recovery after an hour of simulated backlog.

### Real incident investigation — HTTP 402

During development, the FansAPI account reached its credit limit. I opened the failed `RefreshProfileJob` in Horizon and found `permanent_http_402` on the Redis `profiles` queue. Horizon recorded one attempt and zero retries. Retrying immediately would have consumed worker capacity while the credit limit remained in effect.

![Horizon showing permanent_http_402 after one attempt and zero retries](Screenshot%202026-12-23%20at%2012.12.24%E2%80%AFAM.png)

I ran `make failed-jobs` to check Laravel’s PostgreSQL-backed failure records. The job UUID `59f63c65-7ce4-4517-8838-bf7580638f33` matched Horizon. The terminal shows 22:10:47 UTC on 22 December, which corresponds to 00:10:47 on 23 December in Harare.

![Terminal showing the matching RefreshProfileJob UUID in the failed jobs list](Screenshot%202026-12-23%20at%2012.14.56%E2%80%AFAM.png)

**Database check.** The affected `madison420ivy` row recorded `permanent_http_402`. Both `refresh_token` and `next_refresh_at` were null, so the claim was cleared and automatic refreshes were suspended. The row had no previous successful refresh. Both `likes` and `last_success_at` remained null. Separate regression tests in `tests/Feature/ProfileRefreshTest.php` verify that failures preserve an existing count of 120,000.

**Recovery procedure (pending).** Once credits are restored, request a fresh token because the failed job’s original token has been cleared.

```sh
docker compose exec app php artisan profiles:refresh madison420ivy --force
```

Use the database query in section 4 to confirm that `last_success_at` advances, the stored likes match the response, `failure_reason` clears and `next_refresh_at` follows the 24- or 72-hour rule.

## 8. Production response

- **Minutes 0–5.** Compare oldest queue age, accepted writes and last successful refresh age per account. Sample sanitized status codes and field names. Trace job IDs across attempts.
- **Minutes 5–10.** Check upstream schema and rate limits. Pause unsafe writes, isolate the affected account and cap retries. Identify suspect rows from the first false successes.
- **Minutes 10–15.** Replay fixtures and canary a small batch. Compare counts, revisions and timestamps with known good records. Restore verified snapshots or refetch affected profiles in batches.
- **Rollout.** Restart workers gradually. Stop the rollout if valid data changes incorrectly or error and wait rates rise. Revert to a known safe build or pause writes if rollback would restore the data bug. Verify both accounts progress, retry amplification falls and the backlog drains across several refresh cycles.

## 9. Scaling and limits

50 million jobs per day averages 579 jobs/s. At one second per job that implies about 579 concurrent jobs before bursts and retries. Measure peak arrivals, p95 duration, in-flight jobs, attempts per success and largest-account share. Check provider quotas and 429 rates first. If saturated, enforce a shared per-account request budget before adding workers.

Track PostgreSQL row-lock waits, query plans, JSON write volume and cache contention alongside Redis memory, latency and queue age. The scheduler scans 100 IDs at a time but still claims each row individually. The local workload demonstrates recovery at small scale only.
