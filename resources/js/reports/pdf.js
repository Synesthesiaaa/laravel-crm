import { jsPDF } from 'jspdf';

export function reportPdf(report) {
    const document = new jsPDF({ compress: true });
    const margin = 15;
    const maxWidth = document.internal.pageSize.getWidth() - 2 * margin;
    const bottom = document.internal.pageSize.getHeight() - margin;
    const number = new Intl.NumberFormat();
    const count = value => value == null ? 'Unavailable' : number.format(value);
    const rate = (value, denominator) => denominator === 0 ? '—' : (value == null ? 'Unavailable' : value.toFixed(2) + '%');
    const { summary, leads } = report;
    const inventory = leads.inventory;
    const currentMetrics = report.metric_version >= 2;
    const dispositionMetrics = report.metric_version >= 3;
    let cursor = margin;

    function write(text, { size = 10, bold = false } = {}) {
        document.setFont('helvetica', bold ? 'bold' : 'normal');
        document.setFontSize(size);
        const height = size / document.internal.scaleFactor * 1.35;
        for (const line of document.splitTextToSize(text, maxWidth)) {
            if (cursor + height > bottom) {
                document.addPage();
                cursor = margin;
            }
            cursor += height;
            document.text(line, margin, cursor);
        }
    }

    document.setProperties({ title: 'VICIdial Reports' });
    write('VICIdial Reports', { size: 21, bold: true });
    write('CRM campaign ' + report.campaign);
    write('VICIdial campaigns ' + report.mapped_campaigns.replaceAll('|', ', '));
    write('Call period ' + report.start + ' to ' + report.end + ' (' + report.timezone + ')');
    write('Disposition scope ' + report.disposition_scope.replaceAll('_', ' '));
    if (report.ingroups) write('In-groups ' + report.ingroups);
    if (report.observed_at) write('Call report fetched ' + report.observed_at);
    if (report.provisional) write('Provisional period');
    if (report.reconciliation !== 'approved') write('Native VICIdial reconciliation pending');
    write('Report summary', { size: 14, bold: true });
    write('Lead totals: ' + count(inventory?.total) + ' total, ' + count(inventory?.touched) + ' touched, '
        + count(inventory?.untouched) + ' untouched');
    if (dispositionMetrics) write('Unclassified Leads: ' + count(inventory?.unclassified));
    write(currentMetrics ? 'Active Lists: ' + count(inventory?.active_lists) : 'Leads in enabled lists: ' + count(inventory?.active));
    write(count(summary.total_calls) + ' call attempts, ' + count(summary.answered_calls) + ' answered, '
        + rate(summary.answer_rate) + ' answer rate');
    write(count(summary.disposition_calls) + ' calls matching the disposition filter; '
        + count(summary.agents_with_activity) + ' agents with activity');
    if (currentMetrics) {
        write('Contact Rate: ' + rate(summary.contact_rate, summary.total_calls) + ' (' + count(summary.answered_calls)
            + ' answered calls / ' + count(summary.total_calls) + ' total calls)');
        write('Abandoned Rate: ' + rate(summary.abandoned_rate, summary.total_calls) + ' (' + count(summary.abandoned_calls)
            + (dispositionMetrics ? ' abandoned dispositions / ' : ' Agent Not Available / ') + count(summary.total_calls) + ' total calls)');
    } else {
        write('Contact Rate: ' + rate(leads.contact_rate, inventory?.touched) + ' (' + count(leads.connected_leads)
            + ' agent-connected leads / ' + count(inventory?.touched) + ' touched leads since list reset)');
        write('Abandoned Rate: ' + rate(leads.abandoned_rate, leads.human_answered_calls) + ' (' + count(leads.abandoned_calls)
            + ' no-agent drops / ' + count(leads.human_answered_calls) + ' human-answered outbound calls)');
    }
    write('Sales Dispositions: ' + count(leads.sales_calls), { bold: true });
    if (leads.sales_dispositions.length) {
        write(leads.sales_dispositions.map(({ code, count: sales }) => code + ' ' + count(sales)).join(' · '));
    }

    write('VICIdial Lead Lists', { size: 14, bold: true });
    if (!inventory) {
        write('Lead inventory unavailable.');
    } else {
        write('Inventory as of ' + inventory.as_of);
        if (currentMetrics) write('All mapped campaigns ' + inventory.campaigns.join(', '));
        if (dispositionMetrics) write('Summary counts cover active lists. Lead groups use current dispositions.');
        if (!inventory.lists.length) write(currentMetrics ? 'No VICIdial lists in the mapped campaigns.' : 'No VICIdial lists match the selected campaigns.');
        for (const list of inventory.lists) {
            write(list.id + ' · ' + (list.name || 'Unnamed List') + ' (' + list.campaign + ')', { size: 12, bold: true });
            write((list.enabled ? 'Enabled' : 'Disabled') + ' · ' + count(list.total) + ' total · '
                + count(list.touched) + ' touched · ' + count(list.untouched) + ' untouched'
                + (dispositionMetrics ? ' · ' + count(list.unclassified) + ' unclassified' : ''));
            for (const status of list.statuses) {
                const buckets = status.attempts.map(({ count: attempts, leads }) =>
                    (attempts === 100 ? '100+' : attempts) + ' × ' + count(leads));
                const attemptLabel = currentMetrics ? 'VICIdial attempt counter × leads' : 'Call attempts × leads';
                const leadCounts = dispositionMetrics
                    ? count(status.total) + ' total · ' + status.group
                    : count(status.touched) + ' touched · ' + count(status.untouched) + ' untouched';
                write((status.code || 'Unspecified') + ' · ' + leadCounts + ' · ' + attemptLabel + ': ' + buckets.join(', '));
            }
        }
    }

    return document.output('blob');
}
