## Purpose

Keep live Supervisor operations separate from historical Telephony Reports while sharing campaign/server resolution and VICIdial transport safely.
## Requirements
### Requirement: Separate operational and historical aggregation responsibilities
The system SHALL expose Supervisor operational snapshots through a Supervisor-specific aggregation service and SHALL expose historical Telephony Reports through a reporting-specific aggregation service. Shared VICIdial transport and campaign/server resolution MAY be reused, but one controller SHALL NOT own both aggregation concerns.

#### Scenario: Supervisor snapshot is requested
- **WHEN** an authorized supervisor requests the selected CRM campaign's live snapshot
- **THEN** the request uses the Supervisor operational service and returns current-state data, source/freshness metadata, and campaign routing context
- **AND** it does not require historical report aggregation to succeed

#### Scenario: Historical dashboard is requested
- **WHEN** an authorized report user requests a date-range report
- **THEN** the request uses the historical reporting service and returns date-scoped analytical data
- **AND** a real-time agent-status grid is not required to render the report

### Requirement: Normalized Supervisor agent states
The system SHALL map VICIdial status and sub-status values into the normalized states `AVAILABLE`, `ON_CALL`, `PAUSED`, `RINGING`, `QUEUE`, `OFFLINE`, or `UNKNOWN` in the Supervisor service layer. The original VICIdial status SHALL remain available as a diagnostic field.

#### Scenario: VICIdial status maps to an operational state
- **WHEN** an agent row contains a recognized ready, call, ringing, pause, or queue status
- **THEN** the response includes the corresponding normalized state and human-readable label
- **AND** the Blade view does not perform VICIdial-specific string matching

#### Scenario: VICIdial status is not recognized
- **WHEN** an agent row contains an unknown or empty status
- **THEN** the response uses `UNKNOWN` and preserves the original status when present
- **AND** the UI does not display the agent as healthy or available by default

### Requirement: Operational Supervisor snapshot semantics
The Supervisor response SHALL prioritize current operational metrics for the selected CRM campaign, including agents online, available, on call, paused, calls waiting, oldest waiting call, and average wait. Historical call totals and answer rate MAY remain as additive compatibility fields but SHALL NOT be required as primary operational metrics.

#### Scenario: Current queue and agent metrics are available
- **WHEN** the mapped VICIdial server returns parseable operational data
- **THEN** the response includes current agent counts and queue metrics scoped to the selected CRM campaign/server
- **AND** each metric identifies its source and last successful update time

#### Scenario: Operational data is unavailable
- **WHEN** the real-time report cannot be reached or cannot be parsed
- **THEN** unavailable values are `null` or represented as `—` by the UI
- **AND** the response reports `unavailable` or `degraded` rather than treating missing values as zero or healthy

### Requirement: Queue health and operational exceptions
The system SHALL calculate queue health using configured thresholds and available signals. Health SHALL be `HEALTHY`, `WARNING`, `CRITICAL`, or `UNKNOWN`; missing required signals SHALL produce `UNKNOWN`. Operational exception records SHALL be derived only from available data.

#### Scenario: Queue exceeds a configured threshold
- **WHEN** waiting calls, oldest wait, available agents, or other configured queue signals exceed a threshold
- **THEN** the Supervisor response returns the applicable warning or critical state with a human-readable reason
- **AND** the UI shows the state as text in addition to semantic color

#### Scenario: Queue signal is missing
- **WHEN** a required queue signal is not returned by VICIdial and no campaign-scoped fallback exists
- **THEN** queue health is `UNKNOWN`
- **AND** the UI does not show a false `HEALTHY` state

### Requirement: Supervisor operational information architecture
The Supervisor page SHALL present tabs named Agent Status, Queue Monitor, and Live Wallboard. The Agent Status view SHALL show normalized state, state duration when available, calls since login, current call details when available, and `—` for unavailable values. The Queue Monitor SHALL show current queue metrics, short-window queue pressure, and attention-required exceptions. The Live Wallboard SHALL show large operational metrics without duplicating the Reports KPI set.

#### Scenario: Supervisor page renders operational tabs
- **WHEN** a supervisor opens the page for a configured campaign
- **THEN** the page presents Agent Status, Queue Monitor, and Live Wallboard
- **AND** the historical Performance Metrics tab is absent

#### Scenario: Agent data is incomplete
- **WHEN** VICIdial does not provide a card field
- **THEN** the card displays `—` or an explicit unavailable label
- **AND** it does not fabricate a duration, call count, or queue value

### Requirement: Supervisor campaign/server isolation and failure independence
Supervisor and Reports SHALL use the selected CRM campaign to resolve exactly one VICIdial server. They SHALL not mix data from another CRM campaign or server, and a failure in one module's upstream report SHALL not prevent the other module from loading when its own source is available.

#### Scenario: Selected CRM campaign changes
- **WHEN** a supervisor or report user selects another allowed CRM campaign
- **THEN** all subsequent requests use that campaign's mapped server and scope
- **AND** the separate VICIdial campaign session value does not replace the CRM campaign context

#### Scenario: Reports fail while Supervisor is live
- **WHEN** historical report retrieval fails but the operational snapshot source succeeds
- **THEN** Supervisor remains usable with its live data
- **AND** Reports shows a recoverable section-level error

### Requirement: Historical report summary and comparison
The historical reporting service SHALL calculate total calls, answered calls, answer rate, a distinct disposition subtotal, average talk time when available, agents with activity, and calls per agent for the selected CRM campaign and effective local date range using parsed VICIdial raw totals. When comparison is enabled, it SHALL run the same scoped pipeline for the correctly bounded comparison period and show rate changes in percentage points. Each metric SHALL distinguish confirmed zero from empty, unsupported, parse failure, and transport or permission failure; unavailable metrics SHALL remain null in the API and render as `Unavailable` or `â€”`.

#### Scenario: Previous period is selected
- **WHEN** the selected range is Aug 20 through Aug 26 and comparison mode is previous period
- **THEN** the comparison range is Aug 13 through Aug 19
- **AND** each comparable rate shows a percentage-point difference rather than an incorrectly labelled relative percentage change

#### Scenario: No comparison is selected
- **WHEN** comparison mode is disabled
- **THEN** the report omits comparison indicators and still returns the selected-period summary

#### Scenario: A confirmed zero is returned
- **WHEN** VICIdial returns a valid, parseable report for the selected scope with a numeric total of zero
- **THEN** the API marks that metric as confirmed zero and returns numeric zero
- **AND** the UI displays `0` rather than `Unavailable`

#### Scenario: A report is empty or unavailable
- **WHEN** VICIdial returns a recognized empty result, unsupported layout, malformed metric, or transport/permission failure
- **THEN** the affected metric remains null and carries the corresponding availability state
- **AND** the UI displays `Unavailable` or `â€”` rather than silently displaying zero

### Requirement: Historical campaign, disposition, and funnel analysis
The historical report SHALL return campaign comparison rows, a descending disposition Pareto dataset with optional `Other` grouping, the disposition subtotal, disposition table rows, and a call funnel only for stages supported by configured disposition mappings. System disposition scope filters SHALL apply consistently to the disposition subtotal, disposition analysis, status breakdown totals, and campaign top-status values. Changing the disposition scope in the Reports UI SHALL refresh the historical dashboard with the selected scope. All rows and totals SHALL be limited to the selected CRM campaign's enabled mapped VICIdial campaigns, with campaign and disposition codes normalized case-insensitively. Authoritative total-call, answered-call, and hourly-volume metrics SHALL remain based on raw call-status totals and SHALL not be reduced merely because a disposition scope is selected.

#### Scenario: Multiple campaigns have activity
- **WHEN** a date range includes activity from multiple selected VICIdial campaigns
- **THEN** campaign data is aggregated by stable campaign code
- **AND** explicitly confirmed zero counts remain distinguishable from missing campaign data

#### Scenario: Disposition mappings are unavailable
- **WHEN** configured disposition classifications do not define a reliable funnel stage
- **THEN** the unavailable funnel stage is omitted
- **AND** the report does not infer conversion or success from a raw status name

#### Scenario: Disposition rows contain case variants
- **WHEN** VICIdial returns the same disposition code or campaign code with different casing across rows
- **THEN** aggregation uses a normalized key while preserving a display label
- **AND** Pareto ordering, the disposition subtotal, and table rows use summed raw counts

#### Scenario: VICIdial totals are excluded from disposition analysis
- **WHEN** the disposition export includes a `TOTAL`, `TOTAL CALLS`, or equivalent aggregate row or column
- **THEN** the aggregate is excluded from disposition codes, Pareto values, and table breakdowns
- **AND** the disposition total equals the sum of the real disposition counts without double-counting

#### Scenario: All dispositions are selected
- **WHEN** the user selects `All dispositions` and the historical dashboard refreshes
- **THEN** configured system and non-system disposition codes appear in the disposition and status breakdowns
- **AND** total calls and answered calls remain the raw call-status totals

#### Scenario: System dispositions are hidden
- **WHEN** the user selects `Hide system dispositions` and the historical dashboard refreshes
- **THEN** configured system codes are absent from the Pareto data, disposition rows, status totals, funnel inputs, and campaign top-status values
- **AND** non-system codes remain available

#### Scenario: Only system dispositions are selected
- **WHEN** the user selects `System dispositions only` and the historical dashboard refreshes
- **THEN** only configured system codes appear in the Pareto data, disposition rows, status totals, funnel inputs, and campaign top-status values
- **AND** non-system codes are absent

#### Scenario: Scope selection refreshes the dashboard
- **WHEN** the disposition scope control changes on the historical Reports page
- **THEN** the dashboard requests the selected `disposition_scope` without requiring a separate manual refresh action

### Requirement: Reports omit campaign comparison visualization
The historical Reports page SHALL omit the standalone VICIdial campaign-comparison chart and its client-side presentation state while preserving campaign-scoped data required by active status and disposition sections. The reporting API SHALL remain unchanged by this presentation-only removal.

#### Scenario: Historical Reports render without campaign comparison
- **WHEN** an authorized user opens the historical Reports page
- **THEN** the page does not render a `Campaign Comparison` section or `chart-campaign-comparison` element
- **AND** the page continues to render the active call-status, agent-performance, and disposition sections

#### Scenario: Active campaign reporting remains available
- **WHEN** historical report data contains multiple mapped VICIdial campaigns
- **THEN** campaign rows remain available to the status and disposition projections
- **AND** removing the standalone comparison visualization does not change campaign filters, report totals, or API response data

### Requirement: Historical agent aggregation
The historical reporting service SHALL aggregate duplicate agent export/session rows by stable normalized VICIdial agent identifier and SHALL return agent calls, answered calls, contact rate when available, average talk time, total talk time, pause percentage when available, and supported ready/other time values. Display names SHALL NOT be used as the deduplication key. Each time metric SHALL remain unavailable when its source field is absent or unparseable rather than being filled with zero.

#### Scenario: Agent has duplicate session rows
- **WHEN** the same stable VICIdial username appears in multiple sessions or campaigns in the selected range
- **THEN** the primary Agent Performance result contains one aggregated row for that username
- **AND** the totals are summed without merging a different username with a similar display name

#### Scenario: Ready or other time is supplied
- **WHEN** a recognized VICIdial export column supplies ready or other duration
- **THEN** the service parses and aggregates that duration across mapped campaigns
- **AND** the Agent Time Distribution response and UI display the real value

#### Scenario: Ready or other time is unsupported
- **WHEN** VICIdial does not provide a recognized ready or other duration column
- **THEN** the service marks that metric unsupported or unavailable
- **AND** the API and UI do not present it as confirmed zero

### Requirement: Historical report diagnostics and graceful degradation
Raw VICIdial output SHALL be collapsed by default and visible only to authorized technical/admin roles. Each report source and section SHALL expose a readable loading, confirmed-zero, empty, success, unsupported, parsing-failure, transport-failure, or permission-failure state. A successful section SHALL remain visible when another source fails, and the browser SHALL retain the last complete successful dashboard snapshot for the same filter key when a refresh does not provide a trustworthy replacement.

#### Scenario: Normal report user opens the page
- **WHEN** a report user opens the historical dashboard
- **THEN** raw diagnostic output is not part of the primary view
- **AND** the normal page presents actionable empty/loading/error text where data is absent

#### Scenario: One report section fails
- **WHEN** the campaign trend source fails but agent performance succeeds
- **THEN** the agent performance section remains visible
- **AND** the trend section provides a retry/recovery message without displaying credentials or request URLs

#### Scenario: Response parsing fails
- **WHEN** VICIdial returns a non-empty body that does not match a supported report layout
- **THEN** the source is classified as a parse or unsupported-format failure before metric aggregation
- **AND** no malformed field is converted into a confirmed zero

### Requirement: Existing Supervisor notification behavior remains operational
The Supervisor broadcast message form SHALL remain available with its recipient type, recipient, message, confetti option, campaign context, and existing authorization behavior.

#### Scenario: Supervisor sends a broadcast
- **WHEN** an authorized supervisor submits a valid broadcast for the selected CRM campaign
- **THEN** the existing notification endpoint receives the selected campaign context and sends the notification
- **AND** the refactor does not move the functionality into Reports

### Requirement: VICIdial transport diagnostics remain server-scoped and redacted
The system SHALL resolve Non-Agent API requests from the selected CRM campaign's mapped active VICIdial server, preserve explicit per-server URLs, classify HTTP 200 error bodies, and expose safe transport metadata without credentials or unmasked customer data.

#### Scenario: VICIdial returns a login or permission error with HTTP 200
- **WHEN** a mapped server returns an authentication or permission error body with a successful HTTP status
- **THEN** the transport result is classified as `AUTHENTICATION_FAILED` or `PERMISSION_DENIED`
- **AND** the report parser does not treat the body as report rows

#### Scenario: VICIdial returns a valid empty operational feed
- **WHEN** the mapped server returns a recognized no-data response such as `NO LOGGED IN AGENTS`
- **THEN** the source is classified as `REPORT_EMPTY`
- **AND** the Supervisor remains operational without a false degraded warning

### Requirement: Real-time and historical report modes have explicit scopes
The system SHALL expose Live, Today, and Historical report modes. Live SHALL use one normalized Supervisor snapshot per refresh and label rolling metrics with their window. Today SHALL distinguish cumulative midnight-to-now totals from current operational state, prefer the authenticated VICIdial daily report for those totals, and use CRM aggregation only when that report is unavailable. Historical SHALL retain date-range analytics and comparison behavior.

#### Scenario: Live or Today report is refreshed
- **WHEN** an authorized report user selects Live or Today
- **THEN** the report uses the campaign-scoped normalized snapshot and bounded CRM event aggregation
- **AND** Today totals remain cumulative for the selected local calendar day across refreshes and are not replaced by the Live rolling-window values
- **AND** unavailable values remain null or visibly unavailable rather than being replaced with zero

### Requirement: Real-time polling is bounded and freshness-aware
The Reports Live and Today modes SHALL prevent overlapping requests, stop polling while the page is hidden, clean up timers and charts on navigation or mode changes, and expose live, degraded, stale, and unavailable source states.

#### Scenario: A refresh fails after a successful snapshot
- **WHEN** a subsequent real-time refresh fails
- **THEN** the last successful values remain visible with stale/retry context
- **AND** the UI does not show a permanently green live state

### Requirement: Historical Reports use the shared mapped campaign scope
Historical Telephony Reports SHALL resolve the selected CRM campaign through the shared scope resolver, select its assigned VICIdial server, include every enabled mapped VICIdial campaign code by default, serialize the effective campaign set using VICIdial's supported hyphen-delimited multi-campaign format, and filter backend rows to that set using case-insensitive normalization. An optional secondary VICIdial campaign filter SHALL only narrow that set and SHALL never expand it. The same effective scope SHALL be used for current and comparison periods and reflected in the API response.

#### Scenario: Report totals aggregate all mapped campaigns
- **WHEN** CRM campaign `mbsales` maps `mbsales`, `mbsales2`, `cro1`, and `cro2`
- **AND** raw campaign totals are 413, 4326, 21, and 2 calls respectively
- **THEN** the historical report request sends `campaigns=mbsales-mbsales2-cro1-cro2` to VICIdial
- **AND** the CRM report total is 4762 calls
- **AND** rows for `winback` are excluded before aggregation

### Requirement: Local realtime report aggregation is bounded

Local Today totals SHALL use database aggregates, and local rolling totals SHALL process a stable bounded number of call sessions at a time. The implementation SHALL preserve the existing campaign scope, event-window predicate, answered/abandoned counts, disposition ordering, and non-negative wait and talk duration rules.

#### Scenario: Local Today report covers a large day
- **WHEN** the authenticated VICIdial daily report is unavailable and CRM call sessions provide the Today fallback
- **THEN** SQL aggregates return the same totals without hydrating every call session into one application collection

#### Scenario: Rolling window covers multiple pages
- **WHEN** the rolling interval matches more rows than the configured processing chunk
- **THEN** the report processes stable primary-key chunks and returns the same aggregate values

#### Scenario: VICIdial receives all mapped campaign codes
- **WHEN** CRM campaign `mbsales` maps `mbsales`, `mbsales2`, `cro1`, and `cro2`
- **THEN** the historical Non-Agent API request uses `mbsales-mbsales2-cro1-cro2` as its campaign scope
- **AND** it does not send a pipe-delimited value that VICIdial cannot interpret as a campaign list

#### Scenario: Secondary campaign filter cannot escape CRM scope
- **WHEN** a report requests `cro1`
- **THEN** only `cro1` from the CRM campaign's mapped set is included
- **AND** a request for unmapped `winback` is rejected or produces no permitted rows

#### Scenario: Campaign breakdown remains available
- **WHEN** a report aggregates multiple mapped campaigns
- **THEN** the response includes CRM-level totals and a per-mapped-campaign contribution breakdown
- **AND** each campaign's rate is derived from its own raw numerator and denominator

#### Scenario: Campaign code case differs in the source
- **WHEN** a mapped code is stored as `CAMP_A` and VICIdial returns `camp_a`
- **THEN** the row is included in the mapped scope
- **AND** the response emits one canonical campaign contribution rather than an unmapped row

### Requirement: Report rates use weighted raw totals
Combined report rates SHALL be calculated from summed raw numerators and denominators, never by averaging campaign percentages. This applies to answer, contact, conversion, abandonment, and Pareto percentages. Percentage values returned by VICIdial SHALL be treated as diagnostics or ignored for aggregation unless the associated raw numerator and denominator are unavailable and the metric is explicitly marked unsupported.

#### Scenario: Combined answer rate is weighted
- **WHEN** campaign A has 100 calls and 50 answered and campaign B has 900 calls and 90 answered
- **THEN** the combined report contains 1000 calls and 140 answered
- **AND** the answer rate is 14 percent rather than 30 percent

#### Scenario: Disposition percentages are returned in raw rows
- **WHEN** a disposition row contains a count and a display percentage
- **THEN** the service sums counts across campaigns
- **AND** it recalculates the Pareto percentage from the summed count instead of multiplying or averaging the source percentage

### Requirement: Historical agents and dispositions merge across mapped campaigns
Reports SHALL aggregate agent activity and dispositions across all enabled mapped campaigns by stable normalized VICIdial agent identifier or normalized disposition code, while retaining optional campaign-level detail. Aggregation SHALL occur before derived rates, percentages, ordering, and contact-rate calculations. Unmapped campaigns SHALL not appear in any API row, chart series, table row, or total.

#### Scenario: Agent activity is merged
- **WHEN** one agent has 80 calls on `mbsales` and 62 calls on `mbsales2`
- **THEN** the primary agent row contains 142 calls
- **AND** its detail can identify the two campaign contributions

#### Scenario: Dispositions are merged
- **WHEN** `NA` occurs 100 times on `mbsales`, 800 times on `mbsales2`, and 10 times on `cro1`
- **THEN** the CRM-level `NA` total is 910
- **AND** unrelated campaign dispositions are excluded

#### Scenario: Contact rate is derived from scoped totals
- **WHEN** the configured contacted disposition group totals 200 calls and the scoped total-call denominator is 1000
- **THEN** contact rate is 20 percent
- **AND** the rate is unavailable when either required raw total is unavailable

### Requirement: Report scope failure is explicit and safe
Reports SHALL return a not-configured/incomplete state for a missing server or empty mapping and SHALL never substitute all VICIdial campaigns or another CRM campaign's mapping.

#### Scenario: Missing server does not search another server
- **WHEN** the selected CRM campaign has no mapped VICIdial server
- **THEN** the report reports VICIdial routing as not configured
- **AND** it does not query a server assigned to another CRM campaign

### Requirement: VICIdial transport operations and credentials are server-controlled
Agent and Non-Agent API transports SHALL derive operation names, source identifiers, credentials, and agent identity from trusted server-side arguments. Caller parameters SHALL NOT override these transport-owned values. Requests containing reserved transport keys SHALL fail before an HTTP request is sent.

#### Scenario: Lead request attempts to change the Non-Agent operation or credentials
- **WHEN** an authenticated lead-tool request includes a reserved operation, source, user, or password parameter
- **THEN** the request is rejected and no VICIdial request is sent

#### Scenario: Agent API fields attempt to change transport identity
- **WHEN** an Agent API operation receives reserved transport keys in its query or extra parameters
- **THEN** the operation fails safely before contacting VICIdial

#### Scenario: Non-Agent batch contains a reserved parameter
- **WHEN** one batch entry contains a reserved transport key alongside valid entries
- **THEN** the invalid entry fails without a remote request while valid independent entries retain their existing result behavior

#### Scenario: Supervisor target stays separate from transport authentication
- **WHEN** an authorized supervisor requests an action for a CRM user selected by the application
- **THEN** the authenticated supervisor's VICIdial credentials authenticate the request and the selected user's identity is used only as the action target
- **AND** caller-supplied reserved `agent_user` keys remain rejected before the remote request

### Requirement: Agent API failure telemetry excludes credentials
Telephony logging SHALL redact credential values from nested context, messages, and credential-bearing URLs before writing to telephony log channels.

#### Scenario: Agent API connection exception contains credentials in its URL
- **WHEN** the Agent API transport reports a connection exception whose URL contains user or password query parameters
- **THEN** telephony logs contain redacted values and do not contain the supplied credential strings

### Requirement: Current call durations are non-negative
The system SHALL report elapsed call duration as a non-negative number of seconds from the call's answered timestamp through the current time.

#### Scenario: Answered call is in the past
- **WHEN** a call has an `answered_at` timestamp earlier than now
- **THEN** the reported elapsed duration is non-negative and reflects elapsed time

#### Scenario: Answer timestamp is in the future
- **WHEN** a timestamp is ahead of the current clock due to skew
- **THEN** the reported elapsed duration is zero rather than negative

### Requirement: Supervisor state uses the newest session per agent
The system SHALL select the newest eligible VICIdial session for each agent when building an operational snapshot.

#### Scenario: Duplicate sessions exist for an agent
- **WHEN** multiple eligible sessions are returned for one agent
- **THEN** the snapshot uses the session with the newest synchronization time and stable tie-break ordering

### Requirement: Consistent VICIdial analytical reporting

The system SHALL use the unfiltered VICIdial call-status totals for the selected server, campaigns and dates as the headline attempts, answers, and hourly volume. It SHALL show a separately named disposition subtotal and honor explicit disposition scope choices. Today SHALL use the same analytical computation as Historical with both dates set to the current date in the report timezone.

#### Scenario: System dispositions are hidden

- **WHEN** the historical report uses a disposition filter
- **THEN** total attempts, answered attempts, answer rate, and hourly volume stay based on the full filtered-by-campaign and date call-status source
- **AND** the selected disposition population is shown separately

#### Scenario: All dispositions are explicitly requested

- **WHEN** the global default hides system dispositions and the user requests all dispositions
- **THEN** the report uses and displays the requested all-dispositions scope

#### Scenario: An open reporting day is requested

- **WHEN** Today and Historical request the same open reporting day
- **THEN** they use the same date, timezone, mapping, and analytical definitions
- **AND** each response identifies its fetch time and marks its open-day counts provisional

#### Scenario: VICIdial totals are unavailable

- **WHEN** the VICIdial call-status feed fails or contains contradictory or partial counts
- **THEN** the affected headline figures are unavailable
- **AND** CRM session counts cannot replace them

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

### Requirement: Native report reconciliation before campaign approval

The system SHALL expose campaign-level reconciliation approval and support comparing a CRM analytical snapshot with an independent, equivalently scoped native export.

#### Scenario: The native export differs from the CRM snapshot

- **WHEN** an operator compares captured report data from the same date range, campaign scope, timezone, and disposition scope
- **THEN** the reconciliation command identifies missing and mismatched counts and returns a failing status

#### Scenario: The campaign has no reconciliation approval

- **WHEN** Today or Historical is requested for a campaign awaiting Operations approval
- **THEN** the report indicates that native reconciliation is pending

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

### Requirement: Bounded lead inventory snapshot reuse

Today and Historical MAY reuse a successful lead inventory capture for up to 60 seconds when the CRM campaign, dialer, enabled mappings, and configured lead classifications match. The reported capture time SHALL remain the time at which the underlying inventory was obtained.

#### Scenario: A user changes the call period while the inventory is current

- **WHEN** another report requests the same mapped inventory before the capture expires
- **THEN** call statistics follow the new report filters and the inventory retains its original capture timestamp

#### Scenario: Inventory needs a new capture

- **WHEN** the snapshot expires or the scope or classification changes
- **THEN** the next report reads inventory again and a failed read does not become a reusable capture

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

### Requirement: Campaign report disposition groups

Report Disposition Settings SHALL allow a Super Admin to save current lead statuses for Touched and Untouched and call statuses for Abandoned per active CRM campaign. The two lead groups SHALL be mutually exclusive. The settings SHALL normalize case, whitespace, and duplicates, and SHALL apply only to the selected CRM campaign and its authorized mappings.

#### Scenario: An administrator saves disposition groups

- **WHEN** a Super Admin saves touched codes NA and SALE, untouched code NEW, and abandoned codes DROP and AB for a campaign
- **THEN** the assigned reports use those codes for that campaign

#### Scenario: A status is in both lead groups

- **WHEN** a normalized status appears in both Touched and Untouched for the same campaign
- **THEN** validation fails and the existing settings remain in effect

### Requirement: Consistent analytical metrics in downloads

Reports SHALL use the same server-calculated headline metrics, availability states, and inventory timestamp in the page and in its PDF and JPG captures. Exports SHALL label the enabled-list count as Active Lists and expose the capture time of the lead inventory. Existing report and export authorization checks SHALL apply to the snapshot and its download. Previously signed downloads SHALL retain their original metric definitions.

#### Scenario: An operator exports the current report

- **WHEN** a permitted user downloads a PDF or JPG from the current Today or Historical report
- **THEN** its metrics match the visible report values and units
- **AND** the capture reflects the filters and data from the displayed snapshot
- **AND** the JPG contains one image of the full analytical report
- **AND** the PDF fits the capture to the page width and continues on subsequent pages until the report is complete

### Requirement: Agent performance timing and totals

Today and Historical SHALL show total and average wait and pause times for each agent when supported by the scoped VICIdial export. Wait averages SHALL use reported calls. Pause averages SHALL represent the average duration per pause event. The Agent Performance Table footer SHALL show the distinct agent count, sum of calls, and total talk, wait, and pause durations. Talk Time Balance SHALL use the same agent summary and show total calls divided by the number of agents in the table.

#### Scenario: An agent appears across multiple campaign rows

- **WHEN** two mapped export rows contain the same normalized username
- **THEN** both rows contribute to one agent's totals and to the table footer
- **AND** pause-event counts weight the combined pause average

#### Scenario: The export lacks pause-event data

- **WHEN** VICIdial reports total pause time without a usable event count or event average
- **THEN** total pause time remains visible and average pause time is unavailable

### Requirement: Sales conversion percentages

Today and Historical SHALL display sales-disposition calls divided by call attempts and separately divided by answered calls for the selected analytical scope. A missing source or zero denominator SHALL produce no percentage.

#### Scenario: Both denominators are present

- **WHEN** the report contains 100 attempts, 40 answers, and 10 sales-disposition calls
- **THEN** the report shows 10.00% of call attempts and 25.00% of answered calls

### Requirement: Live reports show mapped VICIdial call activity and source coverage

The Live Telephony Reports response SHALL request live agents with the mapped campaign list in the dialer's supported format. It SHALL calculate rolling call counts from the mapped VICIdial database using a bounded timestamp interval and enabled live mappings. It SHALL expose the availability of live agent and rolling call data independently of daily totals.

#### Scenario: Native calls exist without corresponding CRM call sessions

- **WHEN** native outbound or mapped inbound calls fall in the displayed rolling interval
- **THEN** Live counts each scoped call log record once using the report timezone and a start-inclusive, end-exclusive interval
- **AND** answered calls use campaign-specific or global VICIdial answer flags

#### Scenario: A live source is missing while daily totals are usable

- **WHEN** the agent data or rolling call data cannot establish a figure
- **THEN** Live reports the affected figures as unavailable and identifies the affected source
- **AND** it reserves a fully live status for usable live data

#### Scenario: The native call interval is empty

- **WHEN** the mapped call ledger query succeeds with no matching records
- **THEN** Live returns confirmed zero attempts and answers for the interval
