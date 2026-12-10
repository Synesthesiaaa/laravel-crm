## MODIFIED Requirements

### Requirement: Current lead classification by disposition

Today and Historical SHALL classify each current lead by its current VICIdial disposition and the selected CRM campaign's report settings. Untouched SHALL default to NEW until lead groups are saved for that campaign. Statuses outside both configured groups SHALL count as Unclassified. Each disposition row SHALL show its current lead total and group counts. The Lead Lists panel and its visual captures SHALL display only Disposition, Total, and Lead group in the expanded list table.

#### Scenario: Lead history is unavailable

- **WHEN** the current list has two NEW leads and the call history is incomplete or inaccessible
- **THEN** the NEW row shows a total of two and classifies both leads as Untouched under the default settings

#### Scenario: Some statuses are outside the groups

- **WHEN** a current active-list lead has a disposition outside both configured groups
- **THEN** it counts in Total Leads and Unclassified exactly once

#### Scenario: An active list contains attempt distribution data

- **WHEN** the operator expands an active list in the Lead Lists panel
- **THEN** the disposition table shows Disposition, Total, and Lead group
- **AND** the PDF and JPG visual captures use the same columns
