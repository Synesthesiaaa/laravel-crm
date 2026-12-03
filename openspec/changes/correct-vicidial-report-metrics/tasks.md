The report now classifies leads by current VICIdial status. Follow the current reconciliation runbook for active-list totals, configured status groups, and inventory query plans. Earlier lifetime-history tasks and results document the previous implementation.

## 1. Verify VICIdial source contracts

- [ ] 1.1 Obtain a redacted native call-status export with two mapped campaigns and a known Agent Not Available count. Record the status code per campaign, the in-group row format, the report timezone, and which cases require a timestamped source. Confirm whether the unfiltered status breakdown is complete for the exact population in the call totals.
- [ ] 1.2 Verify the read-only inventory query against native list totals. Cross-check `campaigns_list` and per-list `list_info` when existing permissions allow them. Check an enabled empty list, a disabled populated list, and a list for an unmapped campaign.
- [ ] 1.3 Check the deployed outbound, manual, and archive sources and retention policy on a known pre-reset attempt. Establish how the report can verify lifetime coverage, whether current lead IDs survive list moves, and when `called_count` resets. Document any historical segments that cannot be certified.

## 2. Calculate the analytical call rates

- [x] 2.1 Add initially failing regression cases in `tests/Feature/TelephonyReportsDataAccuracyTest.php` and `tests/Feature/ReportsDashboardTest.php`. Use 80 attempts, 20 answers, and 4 Agent Not Available dispositions in one campaign and 20 attempts, 20 answers, and 1 Agent Not Available disposition in another. Assert 40.00% Contact Rate and 5.00% Abandoned Rate with all dispositions and with the abandonment status hidden. Cover Today/Historical parity, in-group and date scoping, a confirmed zero numerator, a zero denominator, missing or partial status pairs, and a failed lead database connection.
- [x] 2.2 In `app/Services/Telephony/HistoricalTelephonyReportService.php`, reuse validated total and answered counts and capture normalized Agent Not Available counts before presentation filtering. Use the verified per-server and per-campaign mapping configuration and the same source window as the call totals. Test campaign-specific code mapping, malformed counts, duplicated totals rows, and unverified code mappings. Use the existing `app/Services/Telephony/ReportingService.php` source path and change the adapter only if the deployed export requires it.
- [x] 2.3 In `app/Http/Controllers/Api/ReportingController.php`, return the analytical rates and their input counts. Keep the response fields read by the current page and exports coherent and remove the overwrite by the old lead and queue-timeout formulas. Preserve the lead-report authorization check and sales disposition behavior. Compare the current call response with the Status Breakdown in the test fixture.

## 3. Calculate lead inventory and lifetime touch

- [x] 3.1 Extend `tests/Feature/VicidialLeadReportServiceTest.php` with two enabled lists, one of them empty, a disabled populated list, and an unmapped list. Use three in-scope leads. Give one lead a failed pre-reset attempt with overlap in the live and archive tables and another lead repeat attempts after a verified list move. Leave the third lead undialed. Assert Total Leads 3, Touched Leads 2, Untouched Leads 1, and Active Lists 2. Add cases for missing lifetime coverage, zero leads, and a narrowed call filter.
- [x] 3.2 Update `app/Services/Telephony/VicidialLeadReportService.php` to use the resolver's historical campaign codes for inventory and keep the current filter scope for any call-based sales data. Count current lead records and distinct enabled list IDs, preserve the legacy `active` unit, and return the inventory scope and capture time with `active_lists`.
- [x] 3.3 Calculate lifetime touch for the current authorized lead IDs using set-based lookups through the existing `VicidialHistoricalCallProvider` connection. A confirmed failed attempt qualifies. Derive untouched counts only within the configured continuous-coverage boundary and return scoped unavailable values otherwise.
- [ ] 3.4 Verify representative production MySQL query plans, indexed lead lookups, and bounded query execution after the mapped VICIdial reporting connection has read access.

## 4. Align the Reports page and downloads

- [x] 4.1 Update `resources/views/reports/index.blade.php` and `resources/views/reports/lead-lists.blade.php` to show the corrected rate denominators, **Active Lists**, the current inventory scope and timestamp, and clear messages for unavailable values. Preserve the list disclosures and make their touched totals agree with the inventory. Identify the source attempt counter in the detail table.
- [x] 4.2 Update `app/Services/Telephony/ReportDownloadService.php`, `resources/views/reports/download.blade.php`, `resources/views/reports/download-script.blade.php`, and `resources/js/reports/pdf.js` so every export path uses the snapshot values and labels. Cover signed legacy snapshots, tampering, role checks, null values, and zero denominators in `tests/Feature/ReportsDashboardTest.php` and `tests/JavaScript/reports-pdf.test.js`.
- [x] 4.3 Update `docs/user-guide/reports.md` with the formulas, reset rule, inventory and call scopes, and unavailable states. Add the native evidence matrix to `docs/operations/vicidial-report-reconciliation.md`.

## 5. Validate and reconcile

- [x] 5.1 Run `php -d memory_limit=1G artisan test --filter='VicidialLeadReportServiceTest|ReportsDashboardTest|TelephonyReportsDataAccuracyTest|HistoricalTelephonyReportServiceTest|RealtimeTelephonyReportAggregationTest|ReconcileVicidialCallReportsTest'`, `npm run test:js`, and `npm run build`. Run Pint on the changed PHP files. Verify an unauthorized user cannot expand the report or export scope.
- [x] 5.2 Use Playwright with fixture-backed VICIdial data. Check Today and Historical, call campaign and disposition filters, stale responses during filtering, list disclosure by keyboard, unavailable states, and matching PDF and JPG downloads. Check layout at 375, 768, 1024, and 1440 pixels, both themes where applicable, and browser console and network failures. Run the Impeccable detector on the changed report views.
- [ ] 5.3 Reconcile attempts, answers, and Agent Not Available counts against independent native exports with matching filters and timezone. Separately reconcile inventory against VICIdial list totals and keyed lifetime attempt evidence taken at the same capture time. Record intentional differences from native since-reset figures. Obtain Operations sign-off before approving verified production figures.
- [x] 5.4 Sync the delta with `openspec/specs/telephony-operations-and-reporting/spec.md` after validation. Check for an overlapping outcome-rate requirement in `reconcile-vicidial-call-reports` so its pending archive cannot restore older wording. Run strict OpenSpec validation.
- [ ] 5.5 Archive after source reconciliation and Operations approval are complete.

## 6. Allow slow analytical responses

- [x] 6.1 Give Today and Historical a 30-second browser deadline and identify timeouts in the existing retry notice. Keep the Live deadline and stale snapshot behavior. Reproduce the five-second failure and verify both analytical modes accept a 5.5-second response in Playwright.

## Verification evidence

- The reporting regression suite passed 46 tests and 518 assertions covering scoped rates, status parsing, read failures, lifetime touch state, list totals, exports, report roles and Operations Insights using synthetic sources.
- The JavaScript suite passed 22 tests. The Vite build passed with chunk-size warnings. Pint, diff checks, and the Impeccable detector passed.
- Playwright used an isolated CRM database and synthetic VICIdial data. It covered widths of 375, 768, 1024, and 1440 pixels, light and dark rendering, keyboard disclosure, Today and Historical, filter scope, a delayed response, unavailable lifetime figures, and PDF and JPG generation. It verified the JPG metric contents and PDF and JPG file signatures. Report requests succeeded. The fixture's global SIP, quick forms, and WebSocket integrations were unavailable.
- The configured VICIdial Non-Agent API returned a closed-day call-status response. The positive-count mapped row had status counts that summed to its call total. That response came through the CRM and does not establish disposition-code identity or independent parity.
- The mapped VICIdial database rejected the read-only probe with SQLSTATE HY000 and driver error 1045. Native list and lifetime attempt reconciliation, production query plans, and Operations sign-off remain open. The change stays active.
