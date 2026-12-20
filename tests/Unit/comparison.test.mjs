import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';

const compile = source => ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const dataUrl = source => `data:text/javascript;base64,${Buffer.from(source).toString('base64')}`;
const read = path => readFile(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8');
const metrics = dataUrl(compile(await read('financialMetrics.ts')));
const trends = dataUrl(compile(await read('financialTrends.ts')).replace("'./financialMetrics'", JSON.stringify(metrics)));
const source = compile(await read('comparison.ts')).replace("'./financialMetrics'", JSON.stringify(metrics)).replace("'./financialTrends'", JSON.stringify(trends));
const { addCompany, removeCompany, canCompare, annualPoint, comparisonPoints, createSequentialLoader } = await import(dataUrl(source));
const company = code => ({ corp_code: code, corp_name: code, stock_code: code });
const [a, b, c, d] = ['a', 'b', 'c', 'd'].map(company);
const row = (id, name, amount, currency = 'KRW') => ({ sj_div: 'IS', account_id: id, account_nm: name, account_detail: null, currency, thstrm_amount: amount, thstrm_add_amount: null });
const revenue = (n, currency) => row('ifrs-full_Revenue', '매출액', n, currency);
const operating = (n, currency) => row('dart_OperatingIncomeLoss', '영업이익', n, currency);
const meta = { fetched_at: '2026-01-01', stale: false };

test('selection enforces two to three unique companies and removal', () => {
    let selected = addCompany([], a);
    assert.equal(canCompare(selected), false);
    assert.strictEqual(addCompany(selected, a), selected);
    selected = addCompany(selected, b);
    assert.equal(canCompare(selected), true);
    selected = addCompany(selected, c);
    assert.strictEqual(addCompany(selected, d), selected);
    assert.equal(canCompare([a, a]), false);
    selected = removeCompany(selected, b.corp_code);
    assert.deepEqual(selected, [a, c]);
    assert.equal(canCompare(removeCompany(selected, a.corp_code)), false);
});

test('comparison preserves precision and losses and excludes missing, zero margins and foreign currencies', () => {
    const point = annualPoint(2024, [revenue('9007199254740993'), operating('-900719925474099')], meta);
    assert.equal(point.revenueText, '9,007조 1,992억 5,474만 993원');
    assert.equal(point.marginText, '-10.00%');
    assert.ok(point.operating < 0);
    assert.equal(point.profit, null);
    assert.equal(annualPoint(2024, [revenue('0'), operating('-5')], meta).margin, null);
    const foreign = annualPoint(2024, [revenue('100', 'USD'), operating('20', 'USD')], meta);
    assert.equal(foreign.revenue, null);
    assert.equal(foreign.margin, null);
    assert.equal(foreign.omittedCurrency, true);
    assert.equal(annualPoint(2024, [revenue('100'), operating('20', 'USD')], meta).margin, null);
    assert.equal(annualPoint(2024, [revenue('100', null)], meta).revenue, null);
});

test('trend comparison keeps years and nulls without substituting zero', () => {
    const points = comparisonPoints([{ year: 2023, data: [revenue('10'), operating('-5')], meta }, { year: 2024, data: null, meta }]);
    assert.deepEqual(points.map(p => p.year), [2023, 2024]);
    assert.equal(points[0].marginText, '-50.00%');
    assert.equal(points[1].revenue, null);
});

test('requests run sequentially and retain successes after an individual failure', async () => {
    const states = {}, calls = [];
    let active = 0;
    const loader = createSequentialLoader((code, state) => { states[code] = state; });
    await loader.run([a, b, c], async item => {
        assert.equal(active++, 0); calls.push(item.corp_code);
        await Promise.resolve(); active--;
        if (item === b) throw new Error('failed');
        return { data: item.corp_code, empty: item === c, stale: false };
    });
    assert.deepEqual(calls, ['a', 'b', 'c']);
    assert.equal(states.a.data, 'a'); assert.equal(states.b.status, 'error'); assert.equal(states.c.status, 'empty');
});

test('condition changes or page exit abort requests and prevent stale results even if abort is ignored', async () => {
    const states = {}, calls = [];
    const loader = createSequentialLoader((code, state) => { states[code] = state; });
    let resolveOld, signal;
    const old = loader.run([a, b], (item, activeSignal) => { calls.push(item.corp_code); signal = activeSignal; return new Promise(resolve => { resolveOld = resolve; }); });
    loader.cancel();
    assert.equal(signal.aborted, true);
    const fresh = loader.run([c], async () => ({ data: 'new', empty: false, stale: false }));
    resolveOld({ data: 'old', empty: false, stale: false });
    await Promise.all([old, fresh]);
    assert.equal(states.a.status, 'loading');
    assert.equal(states.c.data, 'new');
    assert.deepEqual(calls, ['a']);
});
