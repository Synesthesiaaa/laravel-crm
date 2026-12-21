import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync(new URL('../../resources/views/reports/index.blade.php', import.meta.url), 'utf8');
const start = source.indexOf('        async refreshAll() {');
const end = source.indexOf('        startPolling() {', start);
const refresh = new Function('window', 'Alpine', 'return ({' + source.slice(start, end) + '}).refreshAll;');

function report(mode, get) {
    const errors = [];
    return {
        mode,
        filters: { crm_campaign: 'fixture' },
        payloads: {},
        errors,
        reportRequestKey: () => mode,
        renderCharts() {},
        applyDashboard(data) { this.summary = data.summary; },
        applyRealtime(data) { this.summary = data.summary; },
        refreshAll: refresh({ axios: { get } }, { store: () => ({ error: message => errors.push(message) }) }),
    };
}

test('Today and Historical allow a response beyond the default five-second deadline', async () => {
    for (const mode of ['today', 'historical']) {
        const state = report(mode, async (_endpoint, { timeout }) => {
            if ((timeout ?? 5000) <= 5500) throw Object.assign(new Error(), { code: 'ETIMEDOUT' });
            return { data: { data: { summary: { total_calls: 42 } } } };
        });

        await state.refreshAll();

        assert.equal(state.summary?.total_calls, 42);
        assert.equal(state.errorMessage, '');
        assert.equal(state.loading, false);
    }
});

test('Live allows time for the dialer APIs and rolling database query', async () => {
    let received;
    const state = report('live', async (_endpoint, options) => {
        received = options;
        return { data: { data: { summary: {} } } };
    });

    await state.refreshAll();

    assert.ok(received);
    assert.equal(received.timeout, 15000);
});

test('a timeout explains how to retry and keeps the current historical snapshot', async () => {
    const state = report('historical', async () => { throw Object.assign(new Error(), { code: 'ETIMEDOUT' }); });
    state.hasDashboardSnapshot = true;
    state.reportIsCurrent = true;
    state.dashboard = { availability: { status: 'live' } };

    await state.refreshAll();

    assert.match(state.errorMessage, /took too long.*Retry/);
    assert.deepEqual(state.errors, [state.errorMessage]);
    assert.equal(state.dashboard.availability.status, 'stale');
    assert.equal(state.loading, false);
});
