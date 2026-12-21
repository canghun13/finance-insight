import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';

const source = await readFile(new URL('../../resources/js/companyDirectory.ts', import.meta.url), 'utf8');
const code = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { readDirectoryFilters, saveDirectoryFilters, directoryUrl, createDirectoryLoader } = await import(`data:text/javascript;base64,${Buffer.from(code).toString('base64')}`);

test('search conditions survive URL changes and deployment prefixes', () => {
    const filters = { q: '삼성 & 005', sort: 'stock_code', direction: 'desc', page: 3 };
    const url = saveDirectoryFilters(new URL('https://example.test/dev/?view=companies&company=00000001&year=2025'), filters);
    assert.equal(url.pathname, '/dev/');
    assert.equal(url.searchParams.get('company'), '00000001');
    assert.equal(url.searchParams.get('year'), '2025');
    assert.deepEqual(readDirectoryFilters(url), filters);
    const api = directoryUrl('https://example.test/dev/', filters);
    assert.equal(api.pathname, '/dev/api/companies');
    assert.equal(api.searchParams.get('q'), filters.q);
    assert.equal(api.searchParams.get('page'), '3');
    assert.equal(api.searchParams.get('sort'), 'stock_code');
    assert.equal(api.searchParams.get('direction'), 'desc');
});

test('invalid URL conditions use safe defaults and empty search is omitted', () => {
    const filters = readDirectoryFilters(new URL('https://example.test/?company_sort=bad&company_direction=bad&company_page=100001'));
    assert.deepEqual(filters, { q: '', sort: 'corp_name', direction: 'asc', page: 1 });
    assert.equal(directoryUrl('https://example.test/', filters).searchParams.has('q'), false);
    assert.equal(readDirectoryFilters(new URL('https://example.test/?company_page=0')).page, 1);
    assert.equal(Array.from(readDirectoryFilters(new URL(`https://example.test/?company_q=${'가'.repeat(101)}`)).q).length, 100);
});

test('loader cancels old requests and prevents stale success and error updates', async () => {
    const states = [];
    const loader = createDirectoryLoader(state => states.push(state));
    let resolveOld, oldSignal;
    const old = loader.load(new URL('https://example.test/old'), async (_, options) => { oldSignal = options.signal; return await new Promise(resolve => { resolveOld = resolve; }); });
    const expected = { data: [{ corp_code: '00000001' }], pagination: { page: 1, per_page: 20, total: 1, last_page: 1 } };
    await loader.load(new URL('https://example.test/new'), async () => ({ ok: true, json: async () => expected }));
    assert.equal(oldSignal.aborted, true);
    resolveOld({ ok: true, json: async () => ({ data: ['old'] }) });
    await old;
    assert.equal(states.at(-1).result, expected);
    await loader.load(new URL('https://example.test/failure'), async () => ({ ok: false }));
    assert.equal(states.at(-1).error, true);
    let rejectPending;
    const pending = loader.load(new URL('https://example.test/pending'), async () => await new Promise((_, reject) => { rejectPending = reject; }));
    const count = states.length;
    loader.cancel(); rejectPending(new Error('aborted')); await pending;
    assert.equal(states.length, count);
});
