## Why

Supervisors need current lead counts for active lists and campaign-specific control over how VICIdial dispositions contribute to report metrics. A lead's current disposition count is available even when retained call history is incomplete.

## What Changes

- Count lead records inside active VICIdial lists for the inventory headline metrics and keep Active Lists as a separate count.
- Allow Super Admins to configure Touched, Untouched, and Abandoned disposition codes per CRM campaign in Report Disposition Settings.
- Classify current lead inventory by its current VICIdial status. Default Untouched to NEW and show unclassified leads separately.
- Display total lead counts per list disposition and calculate Abandoned Rate from the configured codes against the same unfiltered call total.
- Use consistent counts and metric definitions in Today, Historical, and their downloads.

## Capabilities

### New Capabilities

### Modified Capabilities

- `telephony-operations-and-reporting` covers report disposition settings, inventory definitions, outcome rates, and snapshots.

## Impact

The settings form, report inventory and call aggregation, and signed downloads change. The existing settings table and authorized read-only VICIdial connections supply the data.
