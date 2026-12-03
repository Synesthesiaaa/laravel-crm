import assert from 'node:assert/strict';
import test from 'node:test';
import { inflateSync } from 'node:zlib';
import { reportPdf } from '../../resources/js/reports/pdf.js';

function pdfTextStreams(pdf) {
    return Array.from(pdf.matchAll(/\/Length (\d+)\n\/Filter \/FlateDecode\n>>\nstream\n/g), match => {
        const start = match.index + match[0].length;
        return inflateSync(Buffer.from(pdf.slice(start, start + Number(match[1])), 'latin1')).toString();
    }).join('\n');
}

test('creates a downloadable PDF without a server request, including when inventory is unavailable', async () => {
    const report = {
        metric_version: 2,
        campaign: 'pjli',
        mapped_campaigns: 'CARDS|RENEWAL',
        start: '2026-12-01',
        end: '2026-12-02',
        timezone: 'Asia/Manila',
        disposition_scope: 'exclude_system',
        summary: { total_calls: 80, answered_calls: 10, answer_rate: 12.5, contact_rate: 12.5, abandoned_calls: 4, abandoned_rate: 5 },
        leads: { inventory: null, sales_dispositions: [] },
    };
    const unavailable = reportPdf(report);
    assert.equal(unavailable.type, 'application/pdf');
    assert.match(await unavailable.text(), /^%PDF-/);

    report.leads.inventory = {
        total: 3,
        touched: 2,
        untouched: 1,
        active_lists: 2,
        campaigns: ['CARDS', 'RENEWAL'],
        as_of: '2026-12-02T14:00:00+08:00',
        lists: Array.from({ length: 45 }, (_, id) => ({
            id, name: 'Fixture list', campaign: 'CARDS', enabled: true, total: 3, touched: 2, untouched: 1,
            statuses: [{ code: 'SALE', touched: 2, untouched: 1, attempts: [{ count: 1, leads: 3 }] }],
        })),
    };
    const detailed = Buffer.from(await reportPdf(report).arrayBuffer()).toString('latin1');
    assert.match(detailed, /\/Type \/Pages\s*\/Kids \[[^\]]*\]\s*\/Count [2-9]/);
    assert.ok(detailed.length > unavailable.size);

    const streams = pdfTextStreams(detailed);
    assert.match(streams, /Active Lists: 2/);
    assert.match(streams, /Contact Rate: 12\.50%/);
    assert.match(streams, /Abandoned Rate: 5\.00%/);

    report.metric_version = 3;
    report.leads.inventory.unclassified = 0;
    report.leads.inventory.lists = [{
        id: 1, name: 'Active fixture list', campaign: 'CARDS', enabled: true,
        total: 3, touched: 2, untouched: 1, unclassified: 0,
        statuses: [{ code: 'NEW', total: 1, group: 'untouched', attempts: [{ count: 0, leads: 1 }] }],
    }];
    const classified = pdfTextStreams(Buffer.from(await reportPdf(report).arrayBuffer()).toString('latin1'));
    assert.match(classified, /Unclassified Leads: 0/);
    assert.match(classified, /4 abandoned dispositions \/ 80 total calls/);
    assert.match(classified, /NEW . 1 total . untouched/);
});
