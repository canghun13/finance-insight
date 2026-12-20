import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';

const source = await readFile(new URL('../../resources/js/disclosures.ts', import.meta.url), 'utf8');
const code = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { defaultFilters, filterError, disclosureUrl, displayDate, marketName, makeDisclosureUrl, createDisclosureLoader } = await import(`data:text/javascript;base64,${Buffer.from(code).toString('base64')}`);

test('default period covers 30 inclusive calendar days across a year', () => {
    assert.deepEqual(defaultFilters(new Date(2026, 0, 10)), { corp_code: '', start_date: '2025-12-12', end_date: '2026-01-10', market: '', type: '' });
});
test('validated receipt numbers produce only official DART links', () => {
    assert.equal(disclosureUrl('20260630000001'), 'https://dart.fss.or.kr/dsaf001/main.do?rcpNo=20260630000001');
    assert.equal(disclosureUrl('javascript:alert(1)'), null);
    assert.equal(disclosureUrl('20260630000001&x=1'), null);
    assert.equal(displayDate('20260630'), '2026.06.30');
    assert.equal(marketName('K'), '코스닥'); assert.equal(marketName(null), '—');
});
test('request URL preserves filters and page without blank optional parameters', () => {
    const filters = { ...defaultFilters(new Date(2026, 5, 30)), corp_code: '00000001', type: 'A' };
    const url = makeDisclosureUrl('https://example.test/sub/', filters, 2);
    assert.equal(url.pathname, '/sub/api/disclosures');
    assert.equal(url.searchParams.get('corp_code'), '00000001'); assert.equal(url.searchParams.get('page'), '2');
    assert.equal(url.searchParams.has('market'), false);
});
test('whole-market searches enforce the three-month boundary but company searches can extend it', () => {
    const filter = { ...defaultFilters(), start_date: '2026-03-30', end_date: '2026-06-30' };
    assert.equal(filterError(filter), '');
    filter.start_date = '2026-03-29';
    assert.notEqual(filterError(filter), '');
    filter.corp_code = '00000001';
    assert.equal(filterError(filter), '');
});
test('loader aborts old requests and rejects stale responses and reports failures', async () => {
    const states = []; const loader = createDisclosureLoader(value => states.push(value));
    let resolveOld, signal;
    const old = loader.load(new URL('https://example.test/old'), async (_, options) => { signal = options.signal; return await new Promise(resolve => { resolveOld = resolve; }); });
    const freshResult = { data: [], pagination: { page_no: 1 }, meta: { stale: false } };
    await loader.load(new URL('https://example.test/new'), async () => ({ ok: true, json: async () => freshResult }));
    assert.equal(signal.aborted, true);
    resolveOld({ ok: true, json: async () => ({ data: ['old'] }) });
    await old;
    assert.equal(states.at(-1).result, freshResult);
    await loader.load(new URL('https://example.test/fail'), async () => ({ ok: false }));
    assert.equal(states.at(-1).error, true);
});
