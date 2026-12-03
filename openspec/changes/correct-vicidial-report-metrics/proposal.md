## Why

The CRM Reports page derives Contact Rate and Abandoned Rate from different populations than the call counts operators see in Status Breakdown. Its lead inventory also loses earlier attempts after a list reset and shows a lead count where operators need a count of enabled lists.

## What Changes

- Calculate Contact Rate as answered calls divided by all calls and Abandoned Rate as Agent Not Available dispositions divided by all calls. Use the same campaign, in-group, and date scope as the analytical Status Breakdown.
- Count currently loaded VICIdial lead records across all campaigns mapped to the selected CRM campaign, including records in disabled lists. Count each lead once as touched if it was ever dialed. Count never-dialed leads as untouched when the evidence covers their lifetime.
- Rename the Active Leads card to **Active Lists** and count each enabled VICIdial list once, including enabled lists with zero leads.
- Use consistent definitions in Today, Historical, PDF, and JPG. Show the lead inventory capture time and identify metrics whose source data is unavailable.

## Capabilities

### New Capabilities

### Modified Capabilities

- `telephony-operations-and-reporting` gains explicit call-rate and lead-inventory rules and matching export behavior.

## Impact

- The Laravel analytical report and lead inventory services, Reports Blade views and export templates, reporting regression tests, and reconciliation documentation.
- The analytical API and signed export payload gain a dedicated `active_lists` count. Existing report authorization and campaign mapping bound every request.
- VICIdial supplies call-status counts and current inventory. Lifetime touch counts depend on verified historical coverage or a verified durable attempt indicator.
