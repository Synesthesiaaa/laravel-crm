## MODIFIED Requirements

### Requirement: Reported answers and independently supported outcome rates

The analytical report SHALL calculate Contact Rate and Answer Rate from the answered attempt count and corresponding total call attempts in Status Breakdown. Abandoned Rate SHALL divide the verified Agent Not Available disposition count by that same total call count. The rates SHALL use the selected campaign, in-group, date range and report timezone. Counts SHALL be summed across included groups before rates are calculated. Display-only disposition filters SHALL NOT affect the headline rates.

#### Scenario: Rates agree with Status Breakdown

- **WHEN** the scoped report has 100 total call attempts, 40 answered attempts, and 5 verified Agent Not Available dispositions
- **THEN** Contact Rate is 40.00% and Abandoned Rate is 5.00%
- **AND** the same rates are shown if a display filter hides the Agent Not Available disposition

#### Scenario: Call evidence or a disposition mapping is incomplete

- **WHEN** call totals, answered totals, or status evidence required for a rate is incomplete, contradictory, or unmapped
- **THEN** the affected rate is unavailable and other verified metrics remain visible
- **AND** a disposition count by itself is insufficient to publish a rate

#### Scenario: The call denominator or abandonment numerator is zero

- **WHEN** the call source confirms zero attempts
- **THEN** Contact Rate and Abandoned Rate have no percentage and the report renders a dash
- **AND** when total attempts are positive and the complete status source confirms zero Agent Not Available calls, Abandoned Rate is 0.00%

## ADDED Requirements

### Requirement: Current VICIdial lead inventory across mapped campaigns

Today and Historical SHALL report lead inventory as of its capture time across the enabled VICIdial mappings of the selected CRM campaign. Total Leads SHALL count current loaded lead records from enabled and disabled lists. Active Lists SHALL count each enabled list once. Call-period and call-breakdown filters SHALL NOT narrow the inventory.

#### Scenario: Enabled and disabled lists span mapped campaigns

- **WHEN** the mapped campaigns have one enabled populated list with two leads, one enabled empty list, and one disabled list with one lead
- **THEN** Total Leads is 3 and Active Lists is 2
- **AND** an unmapped campaign adds no leads or lists

#### Scenario: A call filter narrows Status Breakdown

- **WHEN** the user selects one mapped VICIdial campaign for call statistics or changes the report dates
- **THEN** rates follow the call filter and the inventory remains scoped to all enabled mappings of the selected CRM campaign at the displayed capture time

### Requirement: Lifetime touch state for currently loaded leads

Touched Leads SHALL count each currently loaded lead once if it has evidence of at least one placed outbound call attempt, regardless of connection result, repeated attempts, or list resets. Untouched Leads SHALL count current leads with no lifetime attempt when the source can verify this classification. For an inventory with complete lifetime evidence, Touched Leads plus Untouched Leads SHALL equal Total Leads.

#### Scenario: A failed attempt precedes a list reset

- **WHEN** a currently loaded lead has an archived failed outbound attempt before the last reset and another lead has never been dialed
- **THEN** the first lead is touched and the second lead is untouched when lifetime evidence is complete
- **AND** retries and overlapping live and archive rows do not increase the touched-lead count

#### Scenario: Lifetime history was purged

- **WHEN** the required lifetime coverage cannot be established and no durable attempt indicator can verify the classification
- **THEN** the affected touched and untouched counts are unavailable
- **AND** verified inventory totals, active lists, and call rates remain visible

### Requirement: Consistent analytical metrics in downloads

Reports SHALL use the same server-calculated six metrics, availability states, and inventory timestamp in the page, signed PDF, and JPG for the same analytical snapshot. Exports SHALL label the enabled-list count as Active Lists and expose the capture time of the lead inventory. Existing report and export authorization checks SHALL apply to the snapshot and its download.

#### Scenario: An operator exports the current report

- **WHEN** a permitted user downloads a PDF or JPG from the current Today or Historical report
- **THEN** its metrics match the visible report values and units
- **AND** the export reflects the filters and data from the displayed snapshot
