import assert from 'node:assert/strict';
import test from 'node:test';
import { reportPageSlices } from '../../resources/js/reports/pdf.js';

test('continues a tall report without losing or repeating image rows', () => {
    assert.deepEqual(reportPageSlices(5360, 2000, [0, 950, 1920, 2210, 3900, 3980, 5200]), [
        { start: 0, height: 1920 },
        { start: 1920, height: 1980 },
        { start: 3900, height: 1460 },
    ]);
});

test('uses the full page height if there is no nearby row boundary', () => {
    assert.deepEqual(reportPageSlices(4100, 2000, [120]), [
        { start: 0, height: 2000 },
        { start: 2000, height: 2000 },
        { start: 4000, height: 100 },
    ]);
    assert.deepEqual(reportPageSlices(300, 2000, []), [{ start: 0, height: 300 }]);
});
