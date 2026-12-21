## ADDED Requirements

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
