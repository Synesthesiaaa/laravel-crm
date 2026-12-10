# CRM quality engineering

## Purpose

Provide reproducible automated quality and performance checks for the CRM using isolated synthetic data.

## Requirements

### Requirement: Isolated synthetic workloads
The framework SHALL build synthetic CRM data and restrict browser and load execution to a disposable environment.

#### Scenario: Run on a developer or staging host
- **WHEN** a supported fixture scale is started
- **THEN** the framework initializes isolated database and runtime state with outbound delivery disabled

#### Scenario: Exercise the application through a browser
- **WHEN** a synthetic user signs in with a CRM role
- **THEN** normal authorization and CSRF controls apply to that session

### Requirement: Regression evidence
The framework SHALL provide executable quality gates and retain machine-readable results for browser, performance, static, and security checks.

#### Scenario: Measure an HTTP workload
- **WHEN** a workload completes
- **THEN** the runner reports latency percentiles, throughput, errors, and the execution profile

#### Scenario: Evaluate a change
- **WHEN** a comparable reference and candidate result are supplied
- **THEN** the framework reports detected regressions and returns a failing status when a budget is exceeded

#### Scenario: Compare fixture scales
- **WHEN** CI runs smoke workloads at small and medium scale
- **THEN** it gates per-route query-count growth and retains each raw summary even when a latency threshold fails

### Requirement: Restricted profiling and security evidence
Profiling SHALL be opt-in outside production and SHALL require a CRM Super Admin session.

#### Scenario: Profiling is disabled
- **WHEN** the application starts with default configuration or in production
- **THEN** the Pulse and Telescope dashboards are absent

#### Scenario: Inspect synthetic HTTP traffic
- **WHEN** the passive security job runs
- **THEN** it replays known loopback reads through ZAP and retains alerts for the verified synthetic fixture
