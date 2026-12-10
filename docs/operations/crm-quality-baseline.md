# CRM architecture audit and performance baseline

Recorded on 2026-12-09 against source revision `cdb62f2` with the quality framework in the working tree. The application ran on Windows 11, PHP 8.5.6, Laravel 12.70.1, Node 24.11.1, k6 1.5.0, an Intel i5-6500 with four logical cores, and disposable SQLite. The CI matrix targets PHP 8.4 and 8.5. The application behavior was unchanged for these measurements.

## Architecture and coverage map

Route inventory returned 273 routes, including 125 under `admin`, 97 under `api`, and 22 under `horizon`. The checkout contains 83 migrations, 80 controllers, 111 service files, 44 models, six explicit policies, 17 jobs, and 119 Blade views. Middleware covers role and campaign gates, security headers, HTML cache controls, activity logging, feature toggles, throttling, and CSRF in Laravel's web stack. The frontend uses Blade, Alpine, Vite, Tailwind, ApexCharts, Echo/Reverb, and SIP.js.

| Area | Entry points and data | Exercised evidence |
| --- | --- | --- |
| Authentication and authorization | Login and pending-session confirmation, role and campaign middleware, Sanctum, signed URLs, policies | PHPUnit login, CSRF recovery, private-runtime and broadcast-channel tests. Playwright guest redirect, successful role-based sign-in and admin denial checks. |
| Customer records | Lead hopper, forms, campaign-scoped Data Master, records and CSV imports | PHPUnit form submission, records, CSV, agent ownership and Data Master tests. Browser contact search and read paths. k6 records and Data Master. |
| Attendance | Attendance logs and status types, attendance controllers and realtime service | PHPUnit start/end, API validation and staff reporting. Browser CSRF and synthetic start/end journey. k6 attendance. MySQL contention is a separate CI job. |
| Email campaigns | Draft, audience import, approval, snapshot, worker lifecycle, SMTP/Postmark-related feedback and tracking | PHPUnit management, tracking, transition and array-mail tests. Browser campaign listing. k6 listing and a 10,000-recipient in-process benchmark. |
| Dashboards and reports | Dashboard aggregate/layout services, report modes and exports, Operations Insights | PHPUnit aggregation and report accuracy, JS report refresh and PDF tests, browser routes and k6 HTML responses. |
| VICIdial and AMI | Campaign mappings, webhook verification, call sessions, reconciliation, reporting and history synchronization | PHPUnit transport fakes, webhook authorization, synthetic history streams, and browser behavior with the provider absent. No provider parity claim. |
| Ticket management and SMS campaigns | No standalone controllers, routes, models, migrations, or frontend modules were found for these terms | No module-specific test or load claim. |

The scheduler handles retention, queue failure pruning, Horizon snapshots, telephony reconciliation and history, email maintenance and dispatch, and import cleanup. Horizon supervises Redis. Email preparation, user imports, telephony synchronization, and deployments using the database email lane require separate workers. The HTTP fixture uses file sessions and cache, array mail, a null broadcaster, an unmapped VICIdial environment, and no scheduler. The in-process suite and isolated mock test exercised application behavior without sending provider traffic.

## Authenticated HTTP workload

Each smoke run used two virtual users and a 30-second measured workload after warmup. The small run completed 64 workload requests at 1.91 requests/sec. The medium run completed 55 at 1.66 requests/sec. Both recorded 0% workload errors. Host-wide CPU averaged 86.61% and 92.90%, respectively, while other local tooling was active. These measurements are a local baseline with low tail sample counts and high host contention. Use a quiet benchmark host for release decisions.

| Route | Small p50 / p95 / p99 (ms) | Medium p50 / p95 / p99 (ms) | Small / medium SQL p95 (ms) | Small / medium queries p95 | Medium PHP peak p95 (MiB) |
| --- | ---: | ---: | ---: | ---: | ---: |
| Dashboard | 268 / 877 / 962 | 432 / 871 / 1,018 | 147 / 51 | 10 / 10 | 4.53 |
| Records | 293 / 745 / 818 | 422 / 582 / 618 | 200 / 95 | 5 / 5 | 4.36 |
| Data Master | 292 / 791 / 926 | 428 / 1,739 / 1,929 | 94 / 163 | 9 / 9 | 4.61 |
| Attendance | 482 / 987 / 1,049 | 742 / 1,563 / 1,894 | 103 / 179 | 8 / 8 | 4.61 |
| Reports | 277 / 884 / 909 | 474 / 1,019 / 1,088 | 82 / 91 | 6 / 6 | 4.55 |
| Email | 234 / 921 / 1,086 | 386 / 964 / 984 | 93 / 114 | 15 / 15 | 4.45 |

The query growth check passed across a 100× increase in fixture rows. The medium run failed the 1,500 ms latency limit on Data Master and attendance. SQL time makes up a fraction of their observed HTTP tail latency; isolate CPU, filesystem, and worker contention before attributing the result to database execution. Raw k6 summaries preserve counts, process CPU time, and timing distributions.

Machine-readable reference runs and runtime metadata are included for [100 rows](benchmarks/2026-12-09/load-small-smoke/summary.json) and [10,000 rows](benchmarks/2026-12-09/load-medium-smoke/summary.json).

### Additional workload execution

| Workload | Requests | Requests/sec | Workload errors | Slowest route p95 |
| --- | ---: | ---: | ---: | ---: |
| Large smoke, 100,000 rows | 60 | 1.67 | 0% | Dashboard 1.60 s |
| Medium load, 10 virtual users | 612 | 4.89 | 0% | Records 3.54 s |
| Small spike, peak 40 virtual users | 212 | 2.78 | 0% | Attendance 12.32 s |
| Small stress, peak 50 virtual users | 857 | 3.96 | 0% | Email 13.74 s |
| Small soak validation, 8 virtual users for 3 minutes | 811 | 4.42 | 0% | Data Master 2.92 s |

The large smoke run failed its dashboard latency budget. The longer workloads completed the correctness and error-rate gates. Their tail latency and throughput demonstrate the constraints of one local worker under concurrent requests. Run the default 30-minute soak on a dedicated staging benchmark host for sustained-capacity evidence.

## In-process and queue workloads

| Workload | Observed result |
| --- | --- |
| Email audience, 10,000 recipients | Import 32.559 s, campaign freeze 73.643 s, summary 20 ms, export 1.122 s. One synthetic delivery issued 29 queries. Export issued 47 queries and peak memory grew 10 MiB. |
| CRM rolling calls, 10,000 rows | Existing chunked implementation 1,962 ms and 1.59 MiB extra peak memory. Test reference 2,970 ms and 19.89 MiB. Outputs matched. |
| VICIdial historical stream, 10,000 rows | Existing streaming implementation 781 ms and 2.02 MiB extra peak memory. Test reference 653 ms and 42.19 MiB. Outputs matched. |
| Email manifest and totals, 10,000 rows | Current implementation 5.80 ms and 36 KiB extra peak memory. Test reference 9.86 ms and 860 KiB. Outputs matched. |
| Dashboard custom sales, 10,000 rows | Current implementation 208 ms versus 70 ms for the test reference. Both issued 15 queries and outputs matched. |
| Isolated database queue, 100 synthetic jobs | 100 processed, zero remaining, 9.91 jobs/sec. FIFO publish-to-execute p50 7.59 s, p95 9.38 s, p99 9.99 s. The probe publishes the entire batch before starting the worker. |

## Prioritized findings

| Priority | Finding and next experiment |
| --- | --- |
| High | Dependency audits currently fail. Composer reported 42 advisories across nine packages including Laravel and Symfony. npm reported 15 affected packages, including one critical and four high-severity findings. Triage exact advisories from the JSON and update in a dedicated dependency change with the PHP matrix, build and browser suite. |
| Medium | ZAP 2.17.0 reported 14 passive alerts across the fixture login and health pages, with zero high-risk alerts. Medium alerts cover CSP enforcement, framing protection, and third-party script integrity. Review the enforced policy and external assets on a TLS-enabled staging host, then roll out policy updates using the existing report-only feedback. |
| High | Audience freeze took 73.6 s for 10,000 recipients. Trace job wait and preparation separately on MySQL, measure transaction duration and lock waits during a concurrent campaign start, and preserve snapshot integrity before changing batching. |
| Medium | Data Master and attendance exceeded the medium fixture p95 budget. Repeat on a quiet staging runner with representative PHP workers and MySQL, capture route timing and query execution plans, and test simultaneous operator sessions. |
| Medium | Dashboard custom-sales parity passed while elapsed time was about 3× the reference. Repeat with MySQL, realistic distributions, and warm/cold caches before choosing an aggregation or index change. |
| Medium | Vite reported a GrapesJS chunk of 1,145 kB minified, about 302 kB gzip. Measure editor-open navigation separately from sign-in and review the transfer waterfall before splitting additional code. |
| Medium | Queue delay was dominated by FIFO position and local worker timing under the synthetic batch. Repeat by database and Redis lane with their actual worker counts and job mixes on dedicated hardware before setting production SLOs. |

Larastan has an exact baseline for 11 existing findings covering email snapshot types, disposition resource properties, one reporting coalescing expression, and a collection query suggestion. New findings fail the gate. The [runbook](crm-quality-engineering.md) lists the checks and artifact paths.
