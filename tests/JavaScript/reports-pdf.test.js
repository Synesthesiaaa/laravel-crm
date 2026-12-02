import assert from 'node:assert/strict';
import test from 'node:test';
import { reportPdf } from '../../resources/js/reports/pdf.js';

test('creates a downloadable PDF without a server request, including when inventory is unavailable', async () => {
    const report = {
        campaign: 'pjli',
        mapped_campaigns: 'CARDS|RENEWAL',
        start: '2026-12-01',
        end: '2026-12-02',
        timezone: 'Asia/Manila',
        disposition_scope: 'exclude_system',
        summary: { total_calls: 80, answered_calls: 10, answer_rate: 12.5 },
        leads: { inventory: null, sales_dispositions: [] },
    };
    const unavailable = reportPdf(report);
    assert.equal(unavailable.type, 'application/pdf');
    assert.match(await unavailable.text(), /^%PDF-/);

    report.leads.inventory = {
        lists: Array.from({ length: 45 }, (_, id) => ({
            id, name: 'Fixture list', campaign: 'CARDS', enabled: true, total: 3, touched: 2, untouched: 1,
            statuses: [{ code: 'SALE', touched: 2, untouched: 1, attempts: [{ count: 1, leads: 3 }] }],
        })),
    };
    const detailed = await reportPdf(report).text();
    assert.match(detailed, /\/Type \/Pages\s*\/Kids \[[^\]]*\]\s*\/Count [2-9]/);
    assert.ok(detailed.length > unavailable.size);
});
