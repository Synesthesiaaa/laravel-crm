# CID Wrapped

## Implementation plan

1. Persist annual editions, frozen generation runs, personal summaries, and engagement. Stage revisions independently so published snapshots remain readable during regeneration.
2. Calculate personal activity from stable CRM user IDs and bounded date ranges. Build rule-based achievements, personality explanations, and a story from the observed data.
3. Queue bounded batches, recover interrupted dispatches, review generated results, and switch published revisions atomically. Use the existing scheduler, queue, notification feed, and access middleware.
4. Integrate the employee archive, dashboard announcement, keyboard-accessible story, and local PNG export. Add Super Admin controls for edition settings, generation, tests, publication, and participation.
5. Verify time boundaries, source reconciliation, failure recovery, privacy, and the employee workflow with isolated fixtures.

## Source audit

| Source | Available evidence | Limits |
| --- | --- | --- |
| `telephony_call_histories` | User-linked VICIdial observations, direction, campaign, remote call identity, human-answer classifications using the existing report rules | Sync windows do not prove full-year coverage. Older rows need a resync to acquire human-answer flags. The standard history importer has no talk-time or wrap-up measure. |
| `attendance_logs` | User-linked CRM logins and configurable start/end status records | No staff roster, expected shifts, or historical work-status classification for evaluating punctuality, absence, or productive hours. |
| `agent_capture_records` | CRM form captures linked to a user | Captures do not represent sales or conversions. Legacy name-only attribution is not sufficient for this feature. |
| `lead_imports`, `email_campaigns` | User-attributed completed imports and campaign ownership | Campaign ownership does not represent historic team responsibility or individual customer follow-up. |
| Dashboard sales and `crm_call_history` | Dashboard sale rules applied to form records with a user-linked submission receipt | Counts measure verified sales submissions. Customer, payment, and call-to-sale conversion details are outside this source contract. |
| Supervisor | Current campaign-scoped operational views | No effective-dated supervisor, team, or department roster was found. Team totals cannot be attributed to an individual supervisor. |
| User and activity log | CRM roles, account creation dates, and retained activity | The CRM models one organization. Retention and incomplete role history prevent reconstruction of tenure or historic department membership. |
| Ticketing and HR | No authoritative model found for ticket resolution, SLA, CSAT, QA, sales targets, or employment shifts | These metrics require a source contract before they can appear in summaries. |

The role and default campaign determine audience and metric configuration at generation time. Metrics measure a user's own dated source records, including their recorded activity across campaign changes. A current default campaign is not treated as a historical assignment.

## Enable and operate the rollout

1. Build assets with `npm ci` and `npm run build`. Apply the application migration before restarting queue workers and the scheduler. Review online DDL options or schedule a maintenance window for the added indexes on large MySQL tables.
2. Keep Laravel's `schedule:run` cron or equivalent running every minute. It invokes `checkpoints:rollout`, which you can also call directly in staging. Each tick seeds up to 200 users per run and reserves a bounded batch. Review queue state in the Super Admin runs page, failed-job logs, or Horizon.
3. Use the dedicated `checkpoint` queue. `CHECKPOINT_QUEUE_CONNECTION` inherits `QUEUE_CONNECTION` when empty. `CHECKPOINT_QUEUE` sets the lane name. `CHECKPOINT_CONCURRENCY` defaults to 3, sets the production Horizon process cap and scales the per-run dispatch window at 25 pending jobs per configured process. Horizon loads the checkpoint supervisor when the resolved connection is `redis`. For the database lane, supervise `php artisan queue:work database --queue=checkpoint --timeout=75 --tries=3 --max-time=3600` with the desired process count. Use a reservation time above the worker timeout and a shared cache lock store on multi-node installs.
4. Open **Super Admin → CRM Checkpoint** and select the reporting year. It defaults to the year in the application's configured timezone. Choose `Asia/Manila` when that is the reporting calendar. Keep source timezones aligned with how CRM and VICIdial dates are stored.
5. Save timezone, cutoff, audience, thresholds, and brand. Use selected CRM usernames to queue a preview. A test run before cutoff uses the observed period through generation. A private preview can also be published to the selected users as a test edition in their archives.
6. Queue annual generation. Inspect representative role previews and a limited-data recap as soon as the run is ready. Publish manually with zero failed or pending summaries, or set a scheduled publication date. Scheduled editions stage a full-cutoff run after the cutoff day closes. Leave time between cutoff and publication to review results. Annual repeat copies the cutoff pattern, publication date, and settings to the following year.
7. Employees receive the dashboard announcement, private notification, and archive entry. For an interim publication, the recap displays its cutoff. To finalize it after year-end, set the cutoff to December 31, generate a new run and publish it after review. The earlier revision stays available until the switch. Unpublish withdraws access and notifications and turns off scheduled rollout for that edition.

## Metric definitions

- **Calls** use the `call_date` occurrence field used by the rolling CRM report. Legacy rows with no call date use their explicit start time. The employee's stored CRM user ID establishes attribution. Deduplication uses the VICIdial server, source table, and remote unique ID. Inbound and outbound are counted at the call-leg level. Campaign-specific human-answer rules take precedence over global rules. Answer rate divides human-answered calls by all included calls and requires a known classification for each included call. Talk time requires source coverage for every included call.
- **Attendance** counts distinct recorded CRM login dates in the reporting timezone. The streak counts consecutive complete Monday-to-Sunday weeks with the required number of login dates. Reporting starts at CRM account creation if it falls within the edition. Logins cannot establish punctuality, work hours, or productivity.
- **Sales submissions** use the dashboard sale rules captured at generation. The employee's `RECORDED` CRM submission receipts and form creation timestamps establish personal attribution and dates. Counts deduplicate physical form records and omit identifiable CSV imports. The dashboard may also include rows without an employee-linked submission receipt. It groups results by its existing per-agent labels.
- **Captures** count saved user-linked Agent Screen records. **Lead imports** count completed imports and imported rows by uploader. **Email campaigns** count completed campaigns by creator and their stored sent count.
- Growth compares the first and last three complete months. It requires observations for the same metric in all six months and a positive baseline. A personal record compares the latest observed complete month with at least two earlier observed complete months in the same edition.
- **Century Club** uses the first eligible operational count to reach its threshold. It checks calls, sales submissions, captures, imports, then campaigns. **Consistency Champion** uses consecutive qualified weeks. **Growth Milestone** uses recorded period growth. Each rule can be disabled with a zero threshold. Per-role achievement thresholds override edition defaults.
- Personalities evaluate growth, consistency, calls, then other operational activity. The first rule with sufficient evidence supplies a reason. A user below the full-recap threshold or without matching evidence receives the available recap without a personality label.

For reconciliation, pick an employee and completed month. Compare source call identities and flags to VICIdial log results for the same campaign mappings and dates. Compare qualifying form submissions to the dashboard rules and login dates to Attendance Logs. Review missing mappings and coverage gaps separately. Run an approved, bounded call-history backfill for recoverable gaps and regenerate. The recent sync watermark alone cannot confirm full-year history.

## Recovery and privacy

- Use the run's **Failed** filter, failure category, and worker log context to diagnose errors. **Retry failures** queues only failed summaries. A metric-version change requires a new run. A lost dispatch lease becomes eligible again after 20 minutes. The current dispatch token and a per-summary lock prevent duplicate writes.
- Employee access requires authentication, a ready owned summary, and the current published run pointer. Super Admin previews are audited. Test access does not count toward public participation. Administrators can review draft and historical revisions.
- Snapshots are encrypted in the application database. A Redis default cache stores the encrypted snapshot after ownership and publication verification. Recap responses use private, no-store headers. Preserve the app key or previous keys when rotating application encryption. The browser-generated PNG contains the reporting cutoff and selected aggregates. It excludes names, source rows, and customer details.
- CRM role and default campaign membership are established at generation time. The installation has no department, tenant, or effective-dated supervisor roster. The viewer labels metrics by the records that verified them. Department eligibility, historic team metrics, tickets, SLA, CSAT, QA, targets, punctuality, and productive hours depend on authoritative data sources.

## Verification

```text
php vendor/bin/phpunit --no-coverage tests/Feature/CheckpointTest.php tests/Unit/Services/CheckpointStoryTest.php tests/Integration/VicidialHistoricalCallProviderStreamTest.php
npm run test:js
npm run build
php tests/Support/checkpoint-browser.php seed
php -S 127.0.0.1:8887 -t public tests/Support/checkpoint-browser.php
npx playwright test tests/EndToEnd/checkpoint.spec.js --workers=1
```

The browser fixture resets its own private SQLite database and uses synthetic staff and campaigns with remote telephony and email disabled. Set `CHECKPOINT_BROWSER_EXECUTABLE` to a local Chromium or Edge executable if Playwright's packaged Chromium is unavailable.
