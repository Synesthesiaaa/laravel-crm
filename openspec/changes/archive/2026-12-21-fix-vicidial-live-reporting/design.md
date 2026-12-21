## Context

The Supervisor snapshot calls the agent, daily totals, and performance APIs. Telephony Reports uses it for current state and independently needs a precise rolling window for native call activity.

## Decisions

- Use pipe-separated campaign codes for `logged_in_agents` on the selected server. Keep the daily call-status request in its established format.
- Reuse the mapped server's read connection. Aggregate outbound and inbound records by campaign and status within the half-open `call_date` interval in the configured VICIdial report timezone. Restrict both tables to enabled, active mappings. For inbound records, the logged campaign or in-group code must be in that same mapping scope.
- Resolve answered status using the campaign definition first and then the global VICIdial definition. Use configured abandonment codes. Leave unsupported duration averages and incomplete status-derived counts unavailable.
- Report current agent figures and rolling call activity with separate source states. Keep a confirmed zero from an empty successful ledger and show unavailable when a source cannot establish a count. Preserve existing CRM events for Supervisor and as its operational fallback.

## Risks and Mitigations

- A dialer database may be unreachable or deny read access. Catch database failures and expose rolling call data as unavailable.
- Polling may coincide with incomplete or late outcome classification. Show available attempts with an unavailable rate until classifications are complete.
- Bound each call-log query to the configured rolling interval and aggregate before returning rows to PHP. Reuse the existing reporting access boundary and avoid fetching call identities.
