## Context

Today and Historical already share the analytical report and agent export parser. The JPG infographics and client-generated PDF currently draw their own subsets of the data.

## Decisions

- Aggregate agent timing within the authorized report scope by normalized VICIdial username. Show totals over all displayed agents in the table footer. Use the same summary in Talk Time Balance and retain individual call counts in the adjacent chart and Agent Performance Table.
- Calculate wait averages per reported call. For pause averages use an explicit event average or duration divided by the pause-event count. Combine averages using event counts when multiple source rows contribute. Preserve unavailable values when the required inputs are missing.
- Divide the existing sales disposition count by the matching attempted and answered call counts. Use the existing analytical snapshot and display conventions for missing data and zero denominators.
- Capture the rendered report in a browser clone sized to include the full width of the tables. Include active lead-list details, charts and report scope. Exclude the admin debug utility from the image. Encode the same capture as a single JPG or a series of width-fitted PDF pages.
- Keep the signed download endpoint and its legacy metric definitions available for previously authorized snapshots.

## Risks and Trade-offs

- Browser canvas limits can constrain the resolution of very long captures. Bound the raster dimensions while preserving the whole report.
- Remote exports can omit timing columns. Preserve unknown durations and averages in the API and distinguish them from confirmed zero.

## Migration Plan

Deploy the application and rebuilt assets together. The change requires no database migration.
