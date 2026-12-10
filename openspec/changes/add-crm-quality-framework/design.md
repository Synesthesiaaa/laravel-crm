## Context

Laravel 12 and PHPUnit 11 already run on a PHP 8.4 and 8.5 CI matrix. Existing SQL contention tests use disposable MySQL. Production uses database and Redis queue connections. Browser and load checks need persistent synthetic data and a real HTTP session.

## Goals

- Make the safe path the default through a loopback fixture server, fresh database, separate storage, and blocked external providers.
- Reuse existing tests, model factories, and benchmark cases. Add cross-module browser checks and machine-readable regression gates.
- Record fixture scale, execution environment, load scenario, and actual observed results.

## Decisions

- Keep PHPUnit and existing Horizon queue routing. Use Microsoft Playwright for authenticated journeys, Lighthouse CI for frontend metrics, k6 for workload profiles, and ZAP for passive inspection of known synthetic traffic.
- Keep profiling opt-in. Protect profiler access with CRM authorization and sample or disable sensitive collectors.
- Use relative performance gates only against comparable runs. Record SQLite and built-in PHP server constraints independently from staging capacity.

## Risks

- Shared runners have variable timing. Expose per-endpoint metrics and retain raw artifacts, with absolute limits for smoke checks.
- Browser assets and telephony dashboards can attempt outbound access. Deny remote browser traffic and block server-side providers in the fixture environment.
- Ticketing and SMS require confirmed repository entry points before coverage can be claimed.
