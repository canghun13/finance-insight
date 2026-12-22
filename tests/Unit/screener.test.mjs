import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';
const compile = source => ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const metrics = compile(await readFile(new URL('../../resources/js/financialMetrics.ts', import.meta.url), 'utf8'));
const metricsUrl = `data:text/javascript;base64,${Buffer.from(metrics).toString('base64')}`;
const ratioCode = compile(await readFile(new URL('../../resources/js/financialRatios.ts', import.meta.url), 'utf8')).replace("'./financialMetrics'", JSON.stringify(metricsUrl));
const { calculateRatios } = await import(`data:text/javascript;base64,${Buffer.from(ratioCode).toString('base64')}`);
const screenCode = compile(await readFile(new URL('../../resources/js/financialScreener.ts', import.meta.url), 'utf8'));
const { defaults, readFilters, saveFilters, requestUrl, displayScaled, createLoader } = await import(`data:text/javascript;base64,${Buffer.from(screenCode).toString('base64')}`);
const cases = JSON.parse(await readFile(new URL('../Fixtures/screener-ratios.json', import.meta.url), 'utf8'));

test('shared exact ratio fixtures match the detail calculator', () => {
    const ids = ['ifrs-full_Revenue', 'dart_OperatingIncomeLoss', 'ifrs-full_ProfitLoss', 'ifrs-full_Assets', 'ifrs-full_Equity', 'ifrs-full_Liabilities', 'ifrs-full_CurrentAssets', 'ifrs-full_CurrentLiabilities'];
    const names = ['매출액', '영업이익', '당기순이익', '자산총계', '자본총계', '부채총계', '유동자산', '유동부채'];
    const rows = amounts => amounts.map((amount, i) => ({ account_id: ids[i], account_nm: names[i], sj_div: i < 3 ? 'IS' : 'BS', account_detail: null, currency: 'KRW', thstrm_amount: amount, thstrm_add_amount: null }));
    for (const item of cases) {
        const actual = calculateRatios([{ year: 2024, status: 'ok', data: rows(item.previous), stale: false }, { year: 2025, status: 'ok', data: rows(item.current), stale: false }], 2025).at(-1).values;
        assert.deepEqual(Object.values(actual).map(value => value === '—' ? null : Math.round(Number(value.slice(0, -1)) * 100)), item.expected);
    }
});

test('conditions and API URL preserve deployment prefix and unrelated parameters', () => {
    const filter = { ...defaults(), roe_min: '12.50', q: '삼성', page: '2' };
    const url = saveFilters(new URL('https://example.test/dev/?view=screener&company=00000001'), filter);
    assert.equal(readFilters(url).roe_min, '12.50'); assert.equal(url.searchParams.get('company'), '00000001');
    assert.equal(requestUrl('https://example.test/dev/', filter).pathname, '/dev/api/financial-screener');
    assert.equal(displayScaled('-13', true), '-0.13%'); assert.equal(displayScaled('9007199254740993', false), '9,007,199,254,740,993');
});

test('loader aborts and ignores stale requests', async () => {
    const states = []; const loader = createLoader(value => states.push(value)); let finish, signal;
    const old = loader.load(new URL('https://example.test/old'), async (_, options) => { signal = options.signal; return await new Promise(resolve => { finish = resolve; }); });
    await loader.load(new URL('https://example.test/new'), async () => ({ ok: true, json: async () => ({ data: [1] }) }));
    assert.equal(signal.aborted, true); finish({ ok: true, json: async () => ({ data: [2] }) }); await old;
    assert.deepEqual(states.at(-1).data, { data: [1] });
});

test('quarterly parameters use separate API and preserve exact decimal values', () => {
    const filter = { ...defaults(), mode: 'quarter', year: '2026', quarter: '3', basis: 'cumulative', scope: 'OFS', operating_margin_min: '12.34', revenue_min: '9007199254740993.01' };
    const saved = saveFilters(new URL('https://example.test/dev/?view=screener'), filter);
    const restored = readFilters(saved);
    assert.equal(restored.mode, 'quarter'); assert.equal(restored.quarter, '3'); assert.equal(restored.basis, 'cumulative');
    const request = requestUrl('https://example.test/dev/', restored);
    assert.equal(request.pathname, '/dev/api/quarterly-screener');
    assert.equal(request.searchParams.get('revenue_min'), '9007199254740993.01');
    assert.equal(request.searchParams.has('mode'), false);
    assert.equal(displayScaled('9007199254740993.01', false), '9,007,199,254,740,993.01');
    const annual = requestUrl('https://example.test/dev/', { ...filter, mode: 'annual' });
    assert.equal(annual.searchParams.has('quarter'), false);
    assert.equal(annual.searchParams.has('operating_margin_min'), false);
});
