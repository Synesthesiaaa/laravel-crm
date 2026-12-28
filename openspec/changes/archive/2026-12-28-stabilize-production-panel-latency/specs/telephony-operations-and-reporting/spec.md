## ADDED Requirements

### Requirement: Bounded lead inventory snapshot reuse

Today and Historical MAY reuse a successful lead inventory capture for up to 60 seconds when the CRM campaign, dialer, enabled mappings, and configured lead classifications match. The reported capture time SHALL remain the time at which the underlying inventory was obtained.

#### Scenario: A user changes the call period while the inventory is current

- **WHEN** another report requests the same mapped inventory before the capture expires
- **THEN** call statistics follow the new report filters and the inventory retains its original capture timestamp

#### Scenario: Inventory needs a new capture

- **WHEN** the snapshot expires or the scope or classification changes
- **THEN** the next report reads inventory again and a failed read does not become a reusable capture
