import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';

const compile = source => ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const metrics = compile(await readFile(new URL('../../resources/js/financialMetrics.ts', import.meta.url), 'utf8'));
const metricsUrl = `data:text/javascript;base64,${Buffer.from(metrics).toString('base64')}`;
const source = compile(await readFile(new URL('../../resources/js/financialRatios.ts', import.meta.url), 'utf8')).replace("'./financialMetrics'", JSON.stringify(metricsUrl));
const { calculateRatios, createAnnualLoader } = await import(`data:text/javascript;base64,${Buffer.from(source).toString('base64')}`);
const row = (id, name, amount, extra = {}) => ({ sj_div: 'IS', account_id: id, account_nm: name, account_detail: null, currency: 'KRW', thstrm_amount: amount, thstrm_add_amount: null, ...extra });
const balance = (id, name, amount, extra = {}) => row(`ifrs-full_${id}`, name, amount, { sj_div: 'BS', ...extra });
const income = (revenue, operating, profit, extra = {}) => [row('ifrs-full_Revenue', '매출액', revenue, extra), row('dart_OperatingIncomeLoss', '영업이익', operating, extra), row('ifrs-full_ProfitLoss', '당기순이익', profit, extra)];
const balances = (assets, equity, liabilities = '100', currentAssets = '150', currentLiabilities = '50', extra = {}) => [balance('Assets', '자산총계', assets, extra), balance('Equity', '자본총계', equity, extra), balance('Liabilities', '부채총계', liabilities, extra), balance('CurrentAssets', '유동자산', currentAssets, extra), balance('CurrentLiabilities', '유동부채', currentLiabilities, extra)];
const annual = (year, data, status = 'ok') => ({ year, status, data, stale: false });
const values = (current, previous = [], year = 2025) => calculateRatios([annual(year - 1, previous), annual(year, current)], year).at(-1).values;

test('calculates profitability, liquidity, leverage and growth using average balances', () => {
    const result = values([...income('200', '50', '30'), ...balances('400', '200')], [...income('100', '40', '20'), ...balances('200', '100')]);
    assert.deepEqual(result, { roe: '20.00%', roa: '10.00%', netMargin: '15.00%', debtRatio: '50.00%', currentRatio: '300.00%', revenueGrowth: '100.00%', operatingGrowth: '25.00%', profitGrowth: '50.00%' });
});

test('uses exact decimal arithmetic and rounds half away from zero for huge numbers and fractions', () => {
    const result = values([...income('9007199254740993', '0', '-900719925474099.3'), ...balances('6', '6', '1', '0.01', '8')], [...income('9007199254740993', '1', '1'), ...balances('6', '6')]);
    assert.equal(result.netMargin, '-10.00%');
    assert.equal(result.currentRatio, '0.13%');
    const rounding = values([...income('8', '0', '-0.01'), ...balances('6', '6')], [...income('8', '1', '1'), ...balances('6', '6')]);
    assert.equal(rounding.netMargin, '-0.13%');
});

test('omits missing, ambiguous, zero or negative denominators and nonpositive prior growth', () => {
    const result = values([...income('0', '-1', '-5'), ...balances('0', '-10', '100', '30', '0')], [...income('0', '-10', '0'), ...balances('0', '-10')]);
    assert.deepEqual(result, { roe: '—', roa: '—', netMargin: '—', debtRatio: '—', currentRatio: '—', revenueGrowth: '—', operatingGrowth: '—', profitGrowth: '—' });
    assert.equal(values([...income('100', '10', '10'), ...balances('100', '100'), balance('Equity', '자본총계', '100')], [...balances('100', '100')]).roe, '—');
    assert.equal(values([...income('100', '10', '10'), ...balances('100', '100')]).roe, '—');
    assert.equal(values([...income('100', '-10', '-5'), ...balances('100', '100')], [...income('100', '10', '5'), ...balances('100', '100')]).operatingGrowth, '-200.00%');
});

test('requires matching known currencies and never substitutes parent-only profit', () => {
    const current = [...income('100', '10', '10'), ...balances('100', '100')];
    const previous = [...income('50', '5', '5', { currency: 'USD' }), ...balances('100', '100', '1', '1', '1', { currency: 'USD' })];
    const result = values(current, previous);
    assert.equal(result.roe, '—'); assert.equal(result.roa, '—'); assert.equal(result.revenueGrowth, '—');
    assert.equal(values(current.map(item => item.account_id === 'ifrs-full_ProfitLoss' ? { ...item, account_id: 'ifrs-full_ProfitLossAttributableToOwnersOfParent', account_nm: '지배기업 당기순이익' } : item), current).netMargin, '—');
    assert.equal(values(current.map(item => ({ ...item, currency: null })), current).debtRatio, '—');
});

test('zero numerators remain zero and exact-name fallback rejects unrelated or ambiguous IDs', () => {
    const current = [...income('100', '0', '0'), ...balances('100', '100', '0', '0', '20')];
    const previous = [...income('100', '1', '1'), ...balances('100', '100')];
    assert.equal(values(current, previous).netMargin, '0.00%');
    assert.equal(values(current, previous).debtRatio, '0.00%');
    assert.equal(values(current, previous).currentRatio, '0.00%');
    const fallback = current.map(item => item.account_id === 'ifrs-full_Equity' ? { ...item, account_id: '-표준계정코드 미사용-' } : item);
    assert.equal(values(fallback, previous).roe, '0.00%');
    const wrongId = fallback.map(item => item.account_nm === '자본총계' ? { ...item, account_id: 'ifrs-full_Other' } : item);
    assert.equal(values(wrongId, previous).roe, '—');
    assert.equal(values([...current, ...fallback.filter(item => item.account_nm === '자본총계')], previous).roe, '—');
});

test('keeps five years and never borrows earlier-year data through a missing year', () => {
    const result = calculateRatios([annual(2020, [...income('10', '1', '1'), ...balances('10', '10')]), annual(2021, null, 'error'), annual(2022, [...income('20', '2', '2'), ...balances('20', '20')])], 2025);
    assert.deepEqual(result.map(item => item.year), [2021, 2022, 2023, 2024, 2025]);
    assert.equal(result[1].values.revenueGrowth, '—');
    assert.equal(result[1].values.roe, '—');
    assert.deepEqual(calculateRatios([], 2015).map(item => item.year), [2015]);
});

test('loads annual reports sequentially, reuses selected report, and preserves partial failures', async () => {
    const states = [], calls = [];
    const selected = { data: income('20', '10', '5'), meta: { stale: false, fetched_at: '' } };
    const loader = createAnnualLoader(value => states.push(value));
    await loader.load('https://example.test/dev/', '00000001', 2025, 'CFS', selected, async url => {
        calls.push(url);
        if (url.searchParams.get('year') === '2022') return { ok: false };
        return { ok: true, json: async () => ({ data: [], meta: { stale: false } }) };
    });
    assert.equal(calls.length, 5);
    assert.equal(calls[0].pathname, '/dev/api/companies/00000001/financial-statements');
    assert.equal(calls[0].searchParams.get('report'), '11011');
    assert.equal(calls[0].searchParams.get('scope'), 'CFS');
    assert.deepEqual(states.at(-1).years.map(y => y.status), ['empty', 'empty', 'error', 'empty', 'empty', 'ok']);
});

test('cancelled loads cannot overwrite the current result', async () => {
    const states = []; const loader = createAnnualLoader(value => states.push(value));
    let resolveOld, signal;
    const old = loader.load('https://example.test/', '00000001', 2015, 'OFS', null, async (_, options) => { signal = options.signal; return await new Promise(resolve => { resolveOld = resolve; }); });
    await loader.load('https://example.test/', '00000002', 2015, 'OFS', { data: [], meta: { stale: false } });
    assert.equal(signal.aborted, true);
    const count = states.length;
    resolveOld({ ok: true, json: async () => ({ data: income('10', '1', '1'), meta: { stale: false } }) });
    await old;
    assert.equal(states.length, count);
});

test('reuses shared annual rows and stops further requests after a service failure', async () => {
    const states = [], calls = [];
    const shared = [annual(2021, income('10', '1', '1')), annual(2022, null, 'error'), annual(2023, income('20', '2', '2'))];
    const loader = createAnnualLoader(value => states.push(value));
    await loader.load('https://example.test/', '00000001', 2025, 'CFS', null, async url => { calls.push(url); throw new Error('unexpected request'); }, shared);
    assert.equal(calls.length, 0);
    assert.deepEqual(states.at(-1).years.map(item => item.status), ['error', 'ok', 'error', 'ok', 'error', 'error']);
});
