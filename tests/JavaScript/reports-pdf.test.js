import assert from 'node:assert/strict';
import test from 'node:test';
import { inflateSync } from 'node:zlib';
import { reportPdf } from '../../resources/js/reports/pdf.js';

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

    const streams = Array.from(detailed.matchAll(/\/Length (\d+)\n\/Filter \/FlateDecode\n>>\nstream\n/g), match => {
        const start = match.index + match[0].length;
        return inflateSync(Buffer.from(detailed.slice(start, start + Number(match[1])), 'latin1')).toString();
    }).join('\n');
    assert.match(streams, /Active Lists: 2/);
    assert.match(streams, /Contact Rate: 12\.50%/);
    assert.match(streams, /Abandoned Rate: 5\.00%/);
});
