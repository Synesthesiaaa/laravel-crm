## MODIFIED Requirements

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
