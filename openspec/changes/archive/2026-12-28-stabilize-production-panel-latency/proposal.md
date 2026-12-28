## Why

Authenticated CRM pages waited several seconds for their first response. The production PHP-FPM pool repeatedly reached its five-worker limit during the incident, while browser diagnostics added sustained request volume.

## What Changes

- Increase the capacity of the active CRM PHP-FPM pool within measured host headroom.
- Disable Laravel Boost browser log uploads on the production deployment.
- Coalesce concurrent Dashboard summary cache misses and paginate the sales scan by record ID.
- Reuse successful VICIdial lead inventory snapshots briefly across requests for the same mapped scope.
- Verify the result through production logs, health checks, and authenticated browser navigation.

## Capabilities

### New Capabilities

- `production-panel-performance` covers production web-worker capacity, deployment diagnostics, and latency verification.

### Modified Capabilities

- `telephony-operations-and-reporting` records the freshness and scope rules for reusing lead inventory snapshots.

## Impact

The production PHP-FPM pool, Laravel runtime configuration, and Dashboard and Reports services are affected. The change requires a graceful pool reload and rollback copies of the runtime configuration and application files.
