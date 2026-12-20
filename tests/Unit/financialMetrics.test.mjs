import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';

const source = await readFile(new URL('../../resources/js/financialMetrics.ts', import.meta.url), 'utf8');
const javascript = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { selectMetric, metricAmount, operatingMargin, formatMetricAmount } = await import(`data:text/javascript;base64,${Buffer.from(javascript).toString('base64')}`);

function row(account_id, account_nm, amount, extra = {}) {
    return { sj_div: 'IS', account_id, account_nm, account_detail: null, currency: 'KRW', thstrm_amount: amount, thstrm_add_amount: null, ...extra };
}
const revenue = row('ifrs-full_Revenue', '매출액', '333605938000000');
const operating = row('dart_OperatingIncomeLoss', '영업이익', '43601051000000');
const profit = row('ifrs-full_ProfitLoss', '당기순이익', '45206805000000');

test('standard IDs identify values and retain exact precision in Korean units', () => {
    const rows = [revenue, operating, profit];
    assert.equal(metricAmount(selectMetric(rows, 'revenue', false), false), '333조 6,059억 3,800만원');
    assert.equal(metricAmount(selectMetric(rows, 'operating', false), false), '43조 6,010억 5,100만원');
    assert.equal(metricAmount(selectMetric(rows, 'profit', false), false), '45조 2,068억 500만원');
    assert.equal(operatingMargin(selectMetric(rows, 'revenue', false), selectMetric(rows, 'operating', false), false), '13.07%');
});

test('equal IS and CIS duplicates with placeholder details are reconciled, but conflicts are rejected', () => {
    const is = { ...revenue, account_detail: '-' };
    const cis = { ...is, sj_div: 'CIS', thstrm_amount: '333,605,938,000,000' };
    assert.equal(selectMetric([is, cis], 'revenue', false), is);
    assert.equal(selectMetric([is, { ...cis, thstrm_amount: '333605938000001' }], 'revenue', false), undefined);
    assert.equal(selectMetric([is, { ...cis, currency: 'USD' }], 'revenue', false), undefined);
    assert.equal(selectMetric([is, { ...cis, currency: null }], 'revenue', false), undefined);
    assert.equal(selectMetric([is, { ...is }], 'revenue', false), undefined);
    assert.equal(selectMetric([{ ...is, account_detail: '사업 부문' }], 'revenue', false), undefined);
});

test('name fallback requires a missing or explicitly unused standard ID and exact name', () => {
    const noId = row('-표준계정코드 미사용-', '영업이익', '12');
    assert.equal(selectMetric([noId], 'operating', false), noId);
    assert.equal(selectMetric([{ ...noId, account_nm: '영업이익(손실)' }], 'operating', false), undefined);
    assert.equal(selectMetric([{ ...noId, account_id: 'ifrs-full_Other' }], 'operating', false), undefined);
    assert.equal(selectMetric([operating, { ...noId, thstrm_amount: '99' }], 'operating', false), undefined);
});

test('parent and non-controlling profit never substitute for total profit', () => {
    const parent = row('ifrs-full_ProfitLossAttributableToOwnersOfParent', '지배기업 소유주지분 당기순이익', '10');
    const nonControlling = row(null, '비지배지분 당기순이익', '5');
    assert.equal(selectMetric([parent, nonControlling], 'profit', false), undefined);
    assert.equal(selectMetric([parent, nonControlling, profit], 'profit', false), profit);
    assert.equal(selectMetric([{ ...profit, account_nm: '지배기업 당기순이익' }], 'profit', false), undefined);
});

test('quarterly cards and margin use cumulative values only', () => {
    const r = { ...revenue, thstrm_amount: '20', thstrm_add_amount: '100' };
    const o = { ...operating, thstrm_amount: '10', thstrm_add_amount: '25' };
    assert.equal(metricAmount(selectMetric([r], 'revenue', true), true), '100원');
    assert.equal(operatingMargin(r, o, true), '25.00%');
    assert.equal(selectMetric([{ ...r, thstrm_add_amount: null }], 'revenue', true), undefined);
    assert.equal(operatingMargin(r, { ...o, thstrm_add_amount: null }, true), '—');
    assert.equal(operatingMargin(r, { ...o, currency: 'USD' }, true), '—');
    assert.equal(operatingMargin({ ...r, thstrm_add_amount: '0' }, o, true), '—');
});

test('formatting handles negative, non-KRW, decimals, malformed and large values', () => {
    assert.equal(formatMetricAmount('-100010001', 'KRW'), '-1억 1만 1원');
    assert.equal(formatMetricAmount('9007199254740993', 'USD'), '9,007,199,254,740,993 USD');
    assert.equal(formatMetricAmount('1234.56', 'KRW'), '1,234.56 KRW');
    assert.equal(formatMetricAmount('12,34', 'KRW'), '—');
    assert.equal(formatMetricAmount(null, 'KRW'), '—');
});
