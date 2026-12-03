<section class="report-section-shell" aria-labelledby="lead-lists-title">
    <div class="report-section-header">
        <div>
            <h3 id="lead-lists-title" class="report-section-title">VICIdial Lead Lists</h3>
            <p class="text-xs text-[var(--color-on-surface-muted)]">Summary counts cover active lists across all mapped campaigns. Lead groups use current dispositions.</p>
        </div>
        <p class="text-xs text-[var(--color-on-surface-muted)]" x-show="leadReport.inventory"
           x-text="leadReport.inventory ? 'Inventory as of ' + new Date(leadReport.inventory.as_of).toLocaleString(undefined, { timeZone: filters.timezone, timeZoneName: 'short' }) : ''"></p>
    </div>
    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5">
        <template x-for="[label, key] in [['Total Leads', 'total'], ['Touched Leads', 'touched'], ['Untouched Leads', 'untouched'], ['Unclassified Leads', 'unclassified'], ['Active Lists', 'active_lists']]" :key="key">
            <div class="report-comparison-metric">
                <dt class="report-metric-label" x-text="label"></dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums" x-text="reportCount(leadReport.inventory?.[key])"></dd>
            </div>
        </template>
    </dl>
    <p class="mt-3 text-sm text-[var(--color-on-surface-muted)]" x-show="leadReport.source_issue"
       x-text="leadReportSourceMessage"></p>
    <p class="mt-3 text-sm text-[var(--color-on-surface-muted)]" x-show="!leadReport.inventory && !leadReport.source_issue">Lead inventory unavailable.</p>
    <p class="mt-3 text-sm text-[var(--color-on-surface-muted)]" x-show="leadReport.inventory?.lists.length === 0">No VICIdial lists in the mapped campaigns.</p>

    <div class="mt-4 space-y-2">
        <template x-for="list in leadReport.inventory?.lists || []" :key="list.id">
            <details class="rounded-lg border border-[var(--color-border)] p-3">
                <summary class="cursor-pointer">
                    <span class="font-semibold" x-text="list.id + ' · ' + (list.name || 'Unnamed List')"></span>
                    <span class="text-sm text-[var(--color-on-surface-muted)]" x-text="list.campaign + ' · ' + (list.enabled ? 'Enabled' : 'Disabled')"></span>
                    <span class="block text-sm text-[var(--color-on-surface-muted)]"
                          x-text="reportCount(list.total) + ' total · ' + reportCount(list.touched) + ' touched · ' + reportCount(list.untouched) + ' untouched · ' + reportCount(list.unclassified) + ' unclassified'"></span>
                </summary>
                <p x-show="!list.statuses.length" class="mt-2 text-sm text-[var(--color-on-surface-muted)]">This list has no leads.</p>
                <div x-show="list.statuses.length" class="mt-2 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead>
                            <tr>
                                <th scope="col" class="p-2">Disposition</th>
                                <th scope="col" class="p-2 text-right">Total</th>
                                <th scope="col" class="p-2">Lead group</th>
                                <th scope="col" class="p-2">VICIdial attempt counter × leads</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="status in list.statuses" :key="status.code">
                                <tr class="border-t border-[var(--color-border)]">
                                    <th scope="row" class="p-2 font-normal" x-text="status.code || 'Unspecified'"></th>
                                    <td class="p-2 text-right tabular-nums" x-text="reportCount(status.total)"></td>
                                    <td class="p-2" x-text="humanizeLabel(status.group)"></td>
                                    <td class="p-2" x-text="status.attempts.map(bucket => (bucket.count === 100 ? '100+' : bucket.count) + ' × ' + formatNumber(bucket.leads)).join(', ')"></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </details>
        </template>
    </div>
</section>
