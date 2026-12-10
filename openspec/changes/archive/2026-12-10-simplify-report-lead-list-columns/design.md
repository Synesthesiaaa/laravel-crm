## Context

The Lead Lists Blade partial renders the active-list disposition table in both analytical report modes. PDF and JPG captures use the same rendered report.

## Decisions

- Remove the attempt-distribution header and cells from the shared partial.
- Keep the inventory data consumed by API callers and signed report snapshots compatible.
- Check the rendered columns and the expanded list in the Reports browser fixture.
