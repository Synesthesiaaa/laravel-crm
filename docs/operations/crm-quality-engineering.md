# CRM quality engineering

## Install and run

Use PHP 8.4 or 8.5, Node 22.19 or later for Lighthouse CI, Composer, and Grafana k6 1.5.0. Install the locked dependencies and Chromium.

```sh
composer install
npm ci
npm run build
npx playwright install chromium
```

On Linux, use `npx playwright install --with-deps chromium` if browser system libraries are missing. Put k6 on PATH or set `CRM_QA_K6` to its executable. Set `CRM_QA_CHROME` to a recent Chrome executable for Lighthouse if its bundled-browser fallback is incompatible.

```sh
php -d memory_limit=1G vendor/bin/phpunit
php -d memory_limit=1G vendor/bin/phpunit --no-coverage tests/Performance
php -d memory_limit=1G vendor/bin/phpunit --no-coverage tests/Integration/VicidialHistoricalCallProviderStreamTest.php
php -d memory_limit=1G vendor/bin/phpstan analyse --no-progress
npm run test:js
node tools/quality/run.mjs browser small
node tools/quality/run.mjs lighthouse small
node tools/quality/run.mjs profile small
node tools/quality/run.mjs queue small
node tools/quality/run.mjs load small smoke
node tools/quality/run.mjs load medium smoke
node tools/quality/compare.mjs quality-artifacts/load-small-smoke quality-artifacts/load-medium-smoke --scaling
```

For framework coverage use PHPUnit with Xdebug or PCOV. The existing CI job enforces 50% line coverage and exports Clover. MySQL concurrency tests require the disposable MySQL 8.0 service and environment defined in `.github/workflows/ci.yml`.

## Isolation and staging

Run these commands from a clean application checkout on a dedicated staging benchmark host for repeatable measurements. The runner creates a temporary SQLite database, app key, accounts, storage, and cache. It starts a loopback-only PHP server, checks a per-run identity header, and deletes the temporary database when finished. The PHP subprocess inherits only the environment needed for its runtime. Outbound Laravel HTTP, native HTTP and socket functions, and real mail transport are blocked. The fixture has no VICIdial server mappings or credentials and no scheduler. The queue probe processes only its own synthetic queue.

Run MySQL contention tests through the repository's CI service definition for engine-specific checks. Before making production-capacity claims, repeat on a dedicated production-like stack with representative PHP worker counts, database engine and indexes, Redis, queue topology, resource limits, and network-denied synthetic providers. The measured fixture results characterize a single PHP development-server worker with a shared authenticated load session.

| Scale | Lead, attendance, and contact submission rows per table |
| --- | ---: |
| Small | 100 |
| Medium | 10,000 |
| Large | 100,000 |

Rows include primary and secondary campaigns, non-routable contacts, timestamped entries, a contact intake form, and a draft newsletter. The existing recipient benchmark adds an independent 10,000-recipient audience.

## Workload profiles

| Profile | Virtual users | Schedule |
| --- | ---: | --- |
| Smoke | 2 | 30 seconds |
| Load | 10 | 2 minutes |
| Stress | 1–50 | Three one-minute ramps plus a 30-second cooldown |
| Spike | 2–40 | 20-second baseline, 1-second ramp, 20-second spike, 1-second drop, 30-second recovery |
| Soak | 8 | 30 minutes |

Run `node tools/quality/run.mjs load medium stress` or choose the scale and workload in the GitHub Actions dispatch form. Each virtual user rotates through dashboard, records, Data Master, attendance, reports, and email management with a 500 ms pause. The workload measures authenticated server responses while Playwright and Lighthouse measure rendering. The reduced workload excludes live app writes, webhook traffic, and provider calls.

Set `CRM_QA_SOAK_MINUTES` to run a shorter local validation or a longer staging soak. Leave it unset for the 30-minute default.

Results go to `quality-artifacts/`. For repeated or concurrent runs, set a distinct `CRM_QA_ARTIFACT_LABEL` such as `reference` or `candidate`. Compare results on the same host and PHP version.

```sh
node tools/quality/compare.mjs quality-artifacts/reference/load-small-smoke quality-artifacts/candidate/load-small-smoke
```

Smoke budgets are under 1% workload request errors, over 99% successful authenticated checks, p95 below 1,500 ms per route, and p95 below 100 SQL statements per route. The same-runner scaling gate allows three additional queries between small and medium fixtures. The reference comparator gates p95 latency growth at 30% or 25 ms, SQL time at 35% or 5 ms, peak PHP memory at 15% or 1 MiB, and query count at three statements. Each tolerance uses the larger allowance. Comparisons require five observations per measurement and reject incompatible fixture or runtime metadata.

Use per-route p50, p95, and p99, SQL duration, query counts, PHP peak memory and CPU time, and k6 throughput and errors. Host CPU utilization covers every process active during the run. PHP CPU time and server response timings exclude response termination and streamed response completion. Inspect k6 sample count and achieved throughput along with tail latency before drawing capacity conclusions.

## Profiler access

Pulse and Telescope are Composer development dependencies. Enable `PULSE_ENABLED=true` and `TELESCOPE_ENABLED=true` only on an isolated QA or staging deployment with development dependencies installed. Run database migrations with the same environment, clear any stale route cache, and sign in as a CRM Super Admin. The runner's `profile` mode performs this against its disposable database.

Pulse aggregates queue activity and slow jobs and trims its stored data to 24 hours. Set `PULSE_SERVER_METRICS=true` and run `php artisan pulse:check` on the intended Linux host to collect system metrics. Telescope records slow-query timings and masks stored SQL and bindings. The scheduler prunes Telescope entries after 24 hours when enabled. The default profile keeps both collectors disabled.

Horizon already monitors Redis-backed queues. Keep database workers for `email-preparation`, `user-imports`, `telephony-sync`, and `email-campaigns` when that connection uses the database. The disposable queue probe measures a local database worker and FIFO wait. Production queue latency depends on worker count, queue mix, delay, and provider response time.

## Security reporting

The dependency audit job preserves JSON from Composer and npm even when advisories fail the gate. The ZAP job inspects passive results from ordinary GET requests to the synthetic fixture's login and health pages. Start a fresh loopback ZAP daemon with a generated API key, then supply the same key as `CRM_QA_ZAP_KEY` and run `node tools/quality/run.mjs zap small`. The GitHub workflow contains the Docker command. The runner verifies the fixture identity before sending traffic and saves JSON alerts. A high-risk alert fails the gate.

Playwright also checks guest redirects, role enforcement, and CSRF through the real HTTP middleware. Existing tests exercise webhook secrets, signed links, credential redaction, admin policy boundaries, and the faked VICIdial provider.

## Evidence and review

The workflow uploads Playwright screenshots, failure traces, JUnit XML, PHP benchmark output, k6 summaries and runtime metadata, queue results, Lighthouse HTML and JSON, Larastan and ZAP JSON, and test server logs. Existing CI uploads Clover coverage and dependency security reports. Review the [architecture audit and measured baseline](crm-quality-baseline.md) alongside the raw evidence.
