## 1. Reporting Fix

- [x] 1.1 Regress the multi-campaign agent request, rolling scope, status semantics, and failure states.
- [x] 1.2 Correct the live agent request and source health handling.
- [x] 1.3 Read the bounded rolling window from the mapped call ledger and connect it to Live Reports.

## 2. Verification

- [x] 2.1 Verify API, existing Today and Historical behavior, and the related Supervisor paths.
- [x] 2.2 Verify Live Reports in a browser with isolated data.
- [x] 2.3 Sync and validate the reporting specification.

The focused Laravel suite passed 80 tests with 771 assertions. The JavaScript suite passed 58 tests, and the Vite build succeeded. Playwright verified healthy data, missing agents, missing rolling data, confirmed zero, and the Today mode transition at desktop and mobile widths. The fixture did not supply app-wide SIP, Quick Forms, or Reverb services. The reporting requests completed without failures. Both OpenSpec validations passed in strict mode.
