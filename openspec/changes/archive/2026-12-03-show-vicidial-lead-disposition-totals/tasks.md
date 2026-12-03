## 1. Settings and data

- [x] 1.1 Reproduce missing disposition counts and settings behavior with focused tests.
- [x] 1.2 Add validated per-campaign outcome codes to Report Disposition Settings.
- [x] 1.3 Calculate active-list totals and current lead classification. Apply configured abandonment codes to the verified call-status population.

## 2. Presentation and validation

- [x] 2.1 Update report detail, downloads, and the report guide. Preserve earlier signed snapshot definitions.
- [x] 2.2 Run reporting and settings regressions, lint and build, and verify report and settings interactions in Playwright.
- [x] 2.3 Sync OpenSpec.

## Verification

- Reporting and settings tests passed with 41 tests and 476 assertions. The JavaScript suite passed 25 tests. Pint, Vite, and the Impeccable detector passed.
- Playwright used isolated VICIdial fixtures to save and validate campaign codes, verify Today and Historical metrics and keyboard list disclosure, check 375, 768, 1024, and 1440 pixel viewports, and download PDF and JPG. No application errors or failed local responses occurred during the fixture run.
- Production reconciliation remains tracked in the existing reconciliation changes.
