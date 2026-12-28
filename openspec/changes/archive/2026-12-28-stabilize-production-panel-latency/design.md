## Context

Nginx forwards the CRM to the PHP 8.2 `www` pool. The pool reached its five-worker cap repeatedly and requests were observed waiting on its Unix socket. The host had eight logical CPUs and 5.7 GiB of available memory. Sampled PHP workers used about 55 MiB of RSS. Laravel Boost also posted development browser logs to the same pool.

## Goals

- Reduce request queueing during normal operator traffic.
- Stop development browser log uploads from consuming production worker slots.

## Decisions

- Apply a bounded pool override. An initial increase to 16 workers improved the retest, and pool logs still recorded short bursts hitting that limit. Keep twelve workers at startup, ten to sixteen spare workers, and a 24-worker cap to absorb those bursts. At the observed worker RSS, the cap represents roughly 1.3 GiB before accounting for shared pages.
- Enable the pool status listener on a private Unix socket for queue and capacity checks.
- Set `BOOST_ENABLED=false` and `BOOST_BROWSER_LOGS_WATCHER=false` in the deployment environment. Return HTTP 204 at Nginx for stale browser log uploads from pre-deployment tabs. Keep Laravel application, audit, and telephony logs available.
- Use a lock around a cold Dashboard summary cache key and recheck the cache after acquiring it. Requesters retain the existing cache generation and report window. Walk the sales scan by increasing record ID to avoid rescanning prior offset pages.
- Cache a successful lead inventory for 60 seconds by CRM campaign, dialer, mapped campaigns, and lead classification rules. Preserve its capture time and check dialer connectivity and status definitions on each report request. A query failure remains uncached.
- Verify Nginx health, the FPM cap and socket backlog, browser diagnostics traffic, and comparable authenticated route timings.

## Rollout and rollback

Back up the deployment configuration outside the application directory. Validate the effective pool settings and Laravel watcher flag, then reload PHP-FPM gracefully. Restore backed-up files and reload the original configuration on failure.

The production rollback copies are in `/root/crm-runtime-backups/20261228T093307+0800-panel-latency`. The original Nginx vhost and Laravel environment are `nginx-vhost.conf` and `laravel.env`. The original tracked services are in `application-original/`. The original PHP-FPM configuration predates the `zz-crm-panel.conf` override. Validate restored PHP-FPM and Nginx configurations before a graceful reload. The temporary slow trace was disabled after collecting evidence.

## Production verification

- Authenticated sidebar retests measured Dashboard at 0.98 seconds, Data Master at 2.00 seconds, and Attendance at 0.46 seconds. Reports opened in 1.20 seconds after the initial pool change.
- The analytical API returned a fresh inventory in 10.56 seconds and reused it in 3.49 seconds with the same capture timestamp and active-list count. The first uncached inventory remains expensive.
- The PHP service and Nginx remained active. The browser collector was absent after a fresh navigation and stale uploads returned HTTP 204 at Nginx.
- Two PHP-FPM reloads briefly reset upstream connections, producing 11 HTTP 502 responses total. The post-hotfix observation from 09:52:21 through 09:55:56 showed no additional PHP-FPM cap warnings. The socket queue was empty and the local health check returned HTTP 200 in 0.13 seconds at the end of that window.
- The focused suite passed 80 tests and 681 assertions. PHP lint, Pint, and strict OpenSpec validation passed.
