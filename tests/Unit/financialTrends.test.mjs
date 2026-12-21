import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';

const compile = source => ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const metrics = compile(await readFile(new URL('../../resources/js/financialMetrics.ts', import.meta.url), 'utf8'));
const metricsUrl = `data:text/javascript;base64,${Buffer.from(metrics).toString('base64')}`;
const source = compile(await readFile(new URL('../../resources/js/financialTrends.ts', import.meta.url), 'utf8')).replace("'./financialMetrics'", JSON.stringify(metricsUrl));
const { buildTrendPoints } = await import(`data:text/javascript;base64,${Buffer.from(source).toString('base64')}`);
const row = (account_id, account_nm, thstrm_amount, extra = {}) => ({ sj_div: 'IS', account_id, account_nm, account_detail: null, currency: 'KRW', thstrm_amount, thstrm_add_amount: null, ...extra });
const revenue = value => row('ifrs-full_Revenue', '매출액', value);
const operating = value => row('dart_OperatingIncomeLoss', '영업이익', value);
const profit = value => row('ifrs-full_ProfitLoss', '당기순이익', value);
const year = data => [{ year: 2024, data, meta: { fetched_at: '', stale: false } }];

test('retains missing years, negative amounts and exact tooltip values', () => {
    const [point, missing] = buildTrendPoints([...year([revenue('9007199254740993'), operating('-900719925474099'), profit('-2')]), { ...year(null)[0], year: 2025 }]);
    assert.equal(point.operating < 0, true);
    assert.equal(point.revenueText, '9,007조 1,992억 5,474만 993원');
    assert.equal(point.revenueRaw, '9007199254740993');
    assert.equal(point.operatingRaw, '-900719925474099');
    assert.equal(point.marginText, '-10.00%');
    assert.equal(missing.revenue, null);
    assert.equal(missing.margin, null);
});

test('zero revenue has no margin, conflicting accounts and unknown currencies are not plotted', () => {
    const [zero] = buildTrendPoints(year([revenue('0'), operating('-1')]));
    assert.equal(zero.revenue, 0);
    assert.equal(zero.margin, null);
    const [conflict] = buildTrendPoints(year([revenue('100'), revenue('200'), operating('10')]));
    assert.equal(conflict.revenue, null);
    const [currency] = buildTrendPoints(year([{ ...revenue('100'), currency: 'USD' }]));
    assert.equal(currency.revenue, null);
    assert.equal(currency.revenueRaw, null);
    assert.equal(currency.omittedCurrency, true);
});
