## Context

The report payload already includes the active-list count and a boolean status on each list.

## Decision

Use the status to filter the shared Today and Historical panel. Keep the existing list disclosures and use the active-list count for the empty state. The existing API and signed export payloads serve their current callers.
