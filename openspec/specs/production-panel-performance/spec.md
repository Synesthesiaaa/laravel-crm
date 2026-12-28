# Production Panel Performance

## Purpose

Keep authenticated CRM navigation responsive during normal operator traffic and make production capacity changes verifiable and reversible.

## Requirements

### Requirement: Bounded production web-worker capacity

The production CRM SHALL size its active web-worker pool within measured host resources and keep a validated rollback configuration for pool changes.

#### Scenario: Tune a saturated pool

- **WHEN** production logs and socket measurements show request queueing at the worker cap
- **THEN** apply a bounded capacity increase, validate the effective pool configuration, and reload it gracefully
- **AND** check health, queueing, and authenticated response timings under normal traffic

### Requirement: Disable development browser log uploads in production

The CRM deployment SHALL disable Laravel Boost browser log uploads in production while preserving server-side application, audit, and telephony logging.

#### Scenario: Load an authenticated page after activation

- **WHEN** a browser loads a fresh CRM page with the production watcher flag disabled
- **THEN** Laravel SHALL omit the Boost browser log collector from the rendered page

#### Scenario: A tab opened before the deployment sends a browser log

- **WHEN** a tab still running the former collector submits a browser log
- **THEN** the CRM ingress SHALL acknowledge the obsolete upload without dispatching it to PHP or writing a browser log
