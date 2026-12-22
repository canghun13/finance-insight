import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';

const source = await readFile(new URL('../../resources/js/quarterlyTrends.ts', import.meta.url), 'utf8');
const code = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { exactAmount, exactRatio, metric, periodKey, comparable, comparableForMetric, usable, createQuarterLoader } = await import(`data:text/javascript;base64,${Buffer.from(code).toString('base64')}`);

const point = { year: 2025, quarter: 4, status: 'available', currency: 'KRW', period: { quarter_start: '2025-10-01', cumulative_start: '2025-01-01', end: '2025-12-31' }, amounts: { quarter: { revenue: '9007199254740993' }, cumulative: { revenue: '10000000000000001' } }, ratios_scaled_100: { quarter: { revenue_growth: '0' }, cumulative: { roe: '12345' }, balance: { debt_ratio: '-123' } } };
test('keeps exact amounts and hundredths of percent, including zero', () => {
    assert.equal(exactAmount(metric(point, 'quarter', 'revenue')), '9,007,199,254,740,993');
    assert.equal(exactAmount(metric(point, 'cumulative', 'revenue')), '10,000,000,000,000,001');
    assert.equal(exactRatio(metric(point, 'quarter', 'revenue_growth')), '0.00%');
    assert.equal(exactRatio(metric(point, 'cumulative', 'roe')), '123.45%');
    assert.equal(exactRatio(metric(point, 'quarter', 'debt_ratio')), '-1.23%');
    assert.equal(metric(point, 'quarter', 'roe'), null);
    assert.equal(exactAmount(null), '—');
});
test('calculation-unavailable snapshots still expose valid amounts without missing rows blocking comparison', () => {
    const samsung = { ...point, year: 2026, quarter: 3, period: { quarter_start: '2026-07-01', cumulative_start: '2026-01-01', end: '2026-09-30' }, amounts: { quarter: { revenue: '195253209000000' }, cumulative: { revenue: '500626123000000' } } };
    const hynix = { ...samsung, status: 'calculation_unavailable', amounts: { quarter: { revenue: '104615483000000' }, cumulative: { revenue: '300000000000000' } }, ratios_scaled_100: { quarter: {}, cumulative: {}, balance: {} } };
    assert.equal(usable(hynix, 'quarter', 'revenue'), true);
    assert.equal(usable(hynix, 'quarter', 'revenue_growth'), false);
    assert.equal(comparableForMetric([samsung, hynix, undefined], 'quarter', 'revenue', true), true);
    assert.equal(metric(hynix, 'quarter', 'revenue'), '104615483000000');
    assert.equal(metric(samsung, 'cumulative', 'revenue'), '500626123000000');
    assert.equal(periodKey(samsung, 'quarter'), '2026-07-01 ~ 2026-09-30');
    assert.equal(periodKey(samsung, 'cumulative'), '2026-01-01 ~ 2026-09-30');
    assert.equal(comparableForMetric([samsung, { ...hynix, currency: 'USD' }], 'quarter', 'revenue', true), false);
});
test('cancellation prevents old responses from replacing newer data', async () => {
    const updates = []; let finishOld;
    const loader = createQuarterLoader((code, rows) => updates.push([code, rows]));
    const slow = loader.run('https://example.test/dev/', ['old'], 'CFS', async () => await new Promise(resolve => { finishOld = resolve; }));
    await loader.run('https://example.test/dev/', ['new'], 'OFS', async () => new Response(JSON.stringify({ data: [point] })));
    finishOld(new Response(JSON.stringify({ data: [] })));
    await slow;
    assert.deepEqual(updates.map(item => item[0]), ['new']);
});
test('comparison requires actual matching periods and currencies', () => {
    assert.equal(periodKey(point, 'quarter'), '2025-10-01 ~ 2025-12-31');
    assert.equal(periodKey(point, 'cumulative'), '2025-01-01 ~ 2025-12-31');
    assert.equal(comparable([point, { ...point }], 'quarter', true), true);
    assert.equal(comparable([point, { ...point, currency: 'USD' }], 'quarter', true), false);
    assert.equal(comparable([point, { ...point, period: { ...point.period, end: '2026-03-31' } }], 'quarter', false), false);
    assert.equal(comparable([point, undefined], 'quarter', false), false);
    const foreign = { ...point, currency: 'USD' };
    assert.equal(comparable([point, { ...point }, foreign], 'quarter', true), false);
    assert.equal(exactAmount(metric(foreign, 'quarter', 'revenue')), '9,007,199,254,740,993');
    assert.equal(comparable([point, { ...point }, { ...point }], 'quarter', true), true);
});
