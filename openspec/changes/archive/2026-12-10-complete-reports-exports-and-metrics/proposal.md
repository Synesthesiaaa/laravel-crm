## Why

Reports downloads currently summarize a subset of the page, and the agent table lacks several timing metrics and totals needed to compare campaign performance.

## What Changes

- Export the rendered Today or Historical report as one full-height JPG or a width-fitted, paginated PDF.
- Extend Agent Performance and Talk Time Balance with wait and pause metrics, agent call counts, and a totals footer.
- Show sales dispositions as a percentage of call attempts and of answered calls.

## Capabilities

### New Capabilities

### Modified Capabilities

- `telephony-operations-and-reporting` covers visual exports, agent timing and totals, and sales conversion percentages.

## Impact

The change affects the analytical reports API, Reports Blade and JavaScript, client-side export rendering, and report tests. The existing signed PDF route remains available for previously issued snapshots.
