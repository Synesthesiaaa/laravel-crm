## Why

The CRM has extensive PHPUnit coverage and targeted benchmarks. Teams need a reproducible way to exercise the same workflows in a browser, measure performance with synthetic data, and prevent regressions without reaching live systems.

## What Changes

- Add disposable synthetic fixtures, browser journeys, HTTP load profiles, and reproducible benchmark artifacts.
- Extend quality gates with static analysis, frontend performance, and defensive security reports.
- Integrate opt-in Laravel profiling and document how to validate results locally and on isolated staging hosts.

## Capabilities

### New Capabilities

- `crm-quality-engineering` covers isolated acceptance, performance measurement, and evidence reporting.

### Modified Capabilities

None.

## Impact

Applies to test tooling, CI, development dependencies, opt-in diagnostics, and developer documentation. Existing CRM workflows, queue routing, and integration behavior are preserved.
