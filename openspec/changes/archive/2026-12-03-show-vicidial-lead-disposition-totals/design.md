## Context

Today and Historical share the analytical report. Their date and display filters govern call data. List inventory spans the selected CRM campaign's authorized VICIdial mappings and reflects its current state.

## Goals

Make active-list totals and their disposition groups explicit, and let Super Admins set the abandonment numerator for each CRM campaign.

## Decisions

- Save the three normalized code groups for a campaign together in the existing settings store. Reject overlapping lead groups and unknown or inactive CRM campaign IDs using the current authorized settings route.
- Aggregate current list statuses and attempt counters in one read-only inventory query. Classify each grouped status using campaign settings in PHP. Keep disabled list details and exclude their counts from the inventory summary.
- Use the current raw call-status completeness checks for Abandoned Rate. Apply the CRM-level code group to its mapped campaigns. Keep the legacy per-server VICIdial mappings as the fallback for blank abandonment fields.
- Retain the existing list disclosures and settings form controls. Put the total next to each disposition and label the summary scope as active lists. Use the signed snapshot for downloads and version the new metric definitions for older snapshots.

## Risks / Trade-offs

Touch counts now describe current status. A reset that changes the status to NEW changes the inventory classification. Unclassified counts surface configuration gaps and complete the total.

## Migration Plan

The existing settings store supports the new campaign rows. An absent row starts with NEW as Untouched. Clearing a saved lead group leaves that group empty. Clearing Abandoned restores the legacy mapping.
