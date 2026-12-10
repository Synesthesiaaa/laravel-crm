## ADDED Requirements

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

## MODIFIED Requirements

### Requirement: Consistent analytical metrics in downloads

Reports SHALL use the same server-calculated headline metrics, availability states, and inventory timestamp in the page and in its PDF and JPG captures. Exports SHALL label the enabled-list count as Active Lists and expose the capture time of the lead inventory. Existing report and export authorization checks SHALL apply to the snapshot and its download. Previously signed downloads SHALL retain their original metric definitions.

#### Scenario: An operator exports the current report
- **WHEN** a permitted user downloads a PDF or JPG from the current Today or Historical report
- **THEN** its metrics match the visible report values and units
- **AND** the capture reflects the filters and data from the displayed snapshot
- **AND** the JPG contains one image of the full analytical report
- **AND** the PDF fits the capture to the page width and continues on subsequent pages until the report is complete
