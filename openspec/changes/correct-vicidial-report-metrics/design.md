## Context

Today and Historical share `ReportingController::analyticalReport()` and `HistoricalTelephonyReportService`. The analytical response already has total and answered attempts. The dashboard filters its visible disposition breakdown in the parser. The lead report currently defines Contact Rate using verified agent connections since list reset and Abandoned Rate using outbound `QUEUETIMEOUT` events. Its inventory uses `called_since_last_reset` and sums lead records in enabled lists.

## Goals / Non-Goals

Use one analytical calculation for the page and both exports, count the current inventory across all authorized mapped campaigns, and measure lifetime touch state for the current lead records. Keep this change within the existing Reports page and report endpoints. Live rolling metrics, sales classification, dialer behavior, and CRM database schema are outside this change.

## Decisions

### Derive rates in the analytical report

- Use the total and answered attempts already returned for Status Breakdown. For a valid positive denominator, compute `round(100 * answered_calls / total_calls, 2)` for Contact Rate. Reuse the validated count pair that supplies Answer Rate. Aggregate counts across all included groups before rounding.
- Verify the native **Agent Not Available** status code for each mapped campaign from deployed VICIdial status definitions and a native report. Supply those verified mappings through `VICI_REPORT_AGENT_NOT_AVAILABLE_CODES`, keyed by server and campaign. Aggregate matches from unfiltered status pairs in the same `call_status_stats` response as the denominator, before the display-only disposition filter. A status breakdown must account for every call in its source row. An unverified code or incomplete breakdown leaves the rate unavailable.
- Keep the numerator, denominator, and availability available to the API and signed snapshot. Show a dash for a confirmed zero-call denominator and `Unavailable` for missing evidence. A confirmed zero Agent Not Available count with positive total calls is `0.00%`. Partial or contradictory sources and unresolved codes make the affected rate unavailable. A lead-inventory failure cannot suppress a rate whose call evidence succeeded.

### Read the current mapped inventory

- Use the existing campaign resolver and read-only VICIdial connection. Inventory is a snapshot as of capture time for all enabled mappings of the selected CRM campaign. Date, disposition, in-group, and secondary VICIdial campaign filters govern call reporting and leave inventory scope fixed. Record the actual inventory campaign scope separately in the response and exports.
- Enumerate `vicidial_lists` by mapped campaign, counting each list ID once on its server. Left join `vicidial_list` so empty lists are retained. Count current `lead_id` records in enabled and disabled lists. Count `active = Y` lists in a new `active_lists` field, including enabled empty lists, and preserve the unit of the legacy `active` field for existing consumers.
- The documented `campaigns_list` endpoint can verify campaign metadata. `list_info` with `leads_counts=Y` can cross-check `all_leads_count` and the enabled flag for an already known `list_id`. Its `new_leads_count` is a status count. Discover the complete set of lists through the read-only inventory source before using per-list API results, and use existing credentials only where the documented function permissions are already available. The aggregate database read supplies the normal page path. [VICIdial Non-Agent API](https://www.vicidial.org/docs/NON-AGENT_API.txt)

### Establish lifetime attempt evidence

- Verify which deployed sources retain placed outbound attempts, including manual attempts and calls that fail to connect. Begin with current and archived VICIdial outbound logs and any separate manual-dial source required by the deployed version. A verified durable indicator is also valid when it survives resets, reimports, and list moves without promoting undialed leads. `called_since_last_reset`, `NEW` status, and an unverified `called_count` cannot establish lifetime coverage.
- Match attempts by stable server and lead ID against the current authorized lead set. Use indexed existence checks or bounded aggregates that avoid multiplying lead counts across retries, live/archive overlap, or previously assigned lists. A lead still counts after a list reset. An attempt before a list move still qualifies when the stable lead identity is preserved. Use the current list assignment for inventory scope. Record and verify identity assumptions against the deployed server before using this rule.
- The implementation checks current and archived outbound logs by lead ID and accepts `VICI_REPORT_LIFETIME_HISTORY_SINCE` only as an explicitly verified continuous-coverage boundary per server. Classify unmatched leads from that boundary forward as untouched. If logs were purged or coverage cannot be established, return `null` for the affected touched and untouched counts with a source reason. Continue to display independently verified totals and active lists, including when an attempt-table read fails.
- Preserve the existing list details and their current VICIdial `called_count` buckets. Verify the counter semantics and label those buckets so readers can distinguish the source counter from the lifetime touched classification. Use the same lifetime classification for per-list and per-status touched counts.

### Keep the report and exports aligned

- Keep the existing cards, list disclosures, and report tokens. Use short helper text such as “Answered calls ÷ all calls” and “Agent Not Available ÷ all calls.” Label the inventory scope near its capture time and use **Active Lists** throughout. Preserve the existing Answer Rate display and source; it will use the same formula as Contact Rate.
- Have the Blade view, JPG generator, and signed PDF read server-calculated values and matching availability metadata. Version the signed snapshot if its interpretation changes and keep older valid snapshots rendering with their original metric wording. Preserve signed snapshot validation and role/campaign checks. Keep count and rate source states independent and describe unavailable lifetime data in plain language.

## Risks / Trade-offs

- Incomplete archived history can make a never-dialed classification unknowable. Make the affected values unavailable and document recoverable source evidence.
- Campaign-specific codes and in-group report shapes can alter the abandonment count. Require matching native exports and fixtures for the deployed shape before marking the metric verified.
- Lifetime call lookups can be expensive. Inspect MySQL execution plans for representative list sizes and use indexed, set-based reads with bounded execution. Keep credentials and lead-level details out of responses and reconciliation logs.

## Migration Plan

Deploy the Laravel code and views together after fixture, browser, and source checks. Verify the configured report access on the target VICIdial server before marking the figures reconciled. The proposed path uses the existing schema and read-only data. Revert the application release to roll back the display and formulas.

## Open Questions

The metric definitions are confirmed. Deployment checks must establish the exact Agent Not Available mapping, completeness of the scoped status pairs, the outbound attempt sources and retention, and the semantics of `called_count` on the deployed VICIdial version.
