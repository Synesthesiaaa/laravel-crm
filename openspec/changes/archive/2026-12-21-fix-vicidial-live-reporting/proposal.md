## Why

PJLI Live Reports showed zero rolling activity while dial-3 recorded hundreds of calls in the same window. The live agent API rejected the CRM's campaign delimiter with an empty response, and a working daily feed let the overall status show Live despite missing live evidence.

## What Changes

- Send the campaign list in the format accepted by `logged_in_agents`.
- Read rolling attempts and outcomes from timestamped VICIdial call records for the authorized mappings.
- Show partial availability and unavailable figures when the corresponding live source cannot supply evidence.
- Keep the daily and historical report calculations and the existing Supervisor fallbacks.

## Capabilities

### New Capabilities

None.

### Modified Capabilities

- `telephony-operations-and-reporting` covers the Live report's source, window, and health.

## Impact

Telephony Reports uses a bounded, read-only query on the mapped VICIdial database. The change needs no migration or dialer configuration write.
