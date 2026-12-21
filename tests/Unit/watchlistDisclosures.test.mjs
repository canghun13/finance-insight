import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';

const source = await readFile(new URL('../../resources/js/watchlistDisclosures.ts', import.meta.url), 'utf8');
const code = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { watchDisclosureUrl, createWatchDisclosureLoader, markDisclosureRead } = await import(`data:text/javascript;base64,${Buffer.from(code).toString('base64')}`);

test('watchlist feed URL preserves deployment prefix and filters', () => {
    const url = watchDisclosureUrl('https://example.test/dev/', { corpCode: '00000001', type: 'A', page: 2 });
    assert.equal(url.pathname, '/dev/api/watchlist-disclosures');
    assert.equal(url.searchParams.get('corp_code'), '00000001');
    assert.equal(url.searchParams.get('type'), 'A');
    assert.equal(url.searchParams.get('page'), '2');
});

test('read requests use the session and CSRF token and validate identifiers', async () => {
    let captured;
    await markDisclosureRead('https://example.test/dev/', 'csrf', '00000001', '20260630000001', 'proof', async (url, options) => { captured = { url, options }; return { ok: true }; });
    assert.equal(captured.url.pathname, '/dev/api/watchlist-disclosures/00000001/20260630000001/read');
    assert.equal(captured.options.method, 'POST'); assert.equal(captured.options.credentials, 'same-origin'); assert.equal(captured.options.headers['X-CSRF-TOKEN'], 'csrf');
    assert.deepEqual(JSON.parse(captured.options.body), { token: 'proof' });
    await assert.rejects(() => markDisclosureRead('https://example.test/', 'csrf', 'bad', '20260630000001', 'proof'));
    await assert.rejects(() => markDisclosureRead('https://example.test/', 'csrf', '00000001', 'bad', 'proof'));
});

test('loader cancels older results and handles session expiration', async () => {
    const states = []; const loader = createWatchDisclosureLoader(value => states.push(value));
    let finish, signal;
    const old = loader.load(new URL('https://example.test/old'), async (_, options) => { signal = options.signal; return await new Promise(resolve => { finish = resolve; }); });
    const latest = { data: [{ rcept_no: '20260630000001' }] };
    await loader.load(new URL('https://example.test/new'), async () => ({ ok: true, json: async () => latest }));
    assert.equal(signal.aborted, true);
    finish({ ok: true, json: async () => ({ data: ['old'] }) }); await old;
    assert.equal(states.at(-1).result, latest);
    await loader.load(new URL('https://example.test/expired'), async () => ({ ok: false, status: 401 }));
    assert.match(states.at(-1).error, /로그인 세션/);
});
