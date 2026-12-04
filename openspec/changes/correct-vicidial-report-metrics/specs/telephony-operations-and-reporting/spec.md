## MODIFIED Requirements

### Requirement: Reported answers and independently supported outcome rates

The analytical report SHALL calculate Contact Rate and Answer Rate from the answered attempt count and corresponding total call attempts in Status Breakdown. Abandoned Rate SHALL divide the count of the selected CRM campaign's configured Abandoned disposition codes by that same total call count. If the CRM campaign code group is blank or absent, the report SHALL fall back to the existing Agent Not Available mappings per VICIdial campaign. The rates SHALL use the selected campaign, in-group, date range and report timezone. Counts SHALL be summed across included groups before rates are calculated. Display-only disposition filters SHALL NOT affect the headline rates.

#### Scenario: Rates agree with Status Breakdown

- **WHEN** the scoped report has 100 total call attempts, 40 answered attempts, and 5 calls matching configured or fallback abandonment dispositions
- **THEN** Contact Rate is 40.00% and Abandoned Rate is 5.00%
- **AND** the same rates are shown if a display filter hides the abandonment dispositions

#### Scenario: Call evidence or a disposition mapping is incomplete

- **WHEN** call totals, answered totals, or status evidence required for a rate is incomplete, contradictory, or unmapped
- **THEN** the affected rate is unavailable and other verified metrics remain visible
- **AND** a disposition count by itself is insufficient to publish a rate

#### Scenario: The call denominator or abandonment numerator is zero

- **WHEN** the call source confirms zero attempts
- **THEN** Contact Rate and Abandoned Rate have no percentage and the report renders a dash
- **AND** when total attempts are positive and the complete status source confirms zero matching abandonment calls, Abandoned Rate is 0.00%

## ADDED Requirements

### Requirement: Current VICIdial lead inventory across mapped campaigns

Today and Historical SHALL report lead inventory as of its capture time across the enabled VICIdial mappings of the selected CRM campaign. Total Leads and its Touched, Untouched, and Unclassified counts SHALL include only current lead records inside active lists. Active Lists SHALL count each enabled list once, including an empty enabled list. Call-period and call-breakdown filters SHALL NOT narrow the inventory. The Reports panel SHALL show details for active lists only.

#### Scenario: Enabled and disabled lists span mapped campaigns

- **WHEN** the mapped campaigns have one enabled populated list with two leads, one enabled empty list, and one disabled list with one lead
- **THEN** Total Leads is 2 and Active Lists is 2
- **AND** the Reports panel shows both enabled lists and omits the disabled list
- **AND** an unmapped campaign adds no leads or lists

#### Scenario: No active lists are available

- **WHEN** inventory loads and the mapped campaigns have no active lists
- **THEN** the panel displays a no-active-lists message

#### Scenario: A call filter narrows Status Breakdown

- **WHEN** the user selects one mapped VICIdial campaign for call statistics or changes the report dates
- **THEN** rates follow the call filter and the inventory remains scoped to all enabled mappings of the selected CRM campaign at the displayed capture time

### Requirement: Current lead classification by disposition

Today and Historical SHALL classify each current lead by its current VICIdial disposition and the selected CRM campaign's report settings. Untouched SHALL default to NEW until lead groups are saved for that campaign. Statuses outside both configured groups SHALL count as Unclassified. Each disposition row SHALL show its current lead total and group counts.

#### Scenario: Lead history is unavailable

- **WHEN** the current list has two NEW leads and the call history is incomplete or inaccessible
- **THEN** the NEW row shows a total of two and classifies both leads as Untouched under the default settings

#### Scenario: Some statuses are outside the groups

- **WHEN** a current active-list lead has a disposition outside both configured groups
- **THEN** it counts in Total Leads and Unclassified exactly once

### Requirement: Consistent analytical metrics in downloads

Reports SHALL use the same server-calculated headline metrics, availability states, and inventory timestamp in the page, signed PDF, and JPG for the same analytical snapshot. Exports SHALL label the enabled-list count as Active Lists and expose the capture time of the lead inventory. Existing report and export authorization checks SHALL apply to the snapshot and its download. Previously signed downloads SHALL retain their original metric definitions.

#### Scenario: An operator exports the current report

- **WHEN** a permitted user downloads a PDF or JPG from the current Today or Historical report
- **THEN** its metrics match the visible report values and units
- **AND** the export reflects the filters and data from the displayed snapshot
