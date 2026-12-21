import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { test } from 'node:test';
import { effectScope, ref } from 'vue';
import ts from 'typescript';

const source = await readFile(new URL('../../resources/js/useWatchlist.ts', import.meta.url), 'utf8');
const code = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.CommonJS } }).outputText;
const exports = {};
new Function('require', 'exports', code)(createRequire(import.meta.url), exports);
const settle = () => new Promise(resolve => setImmediate(resolve));

test('shared watchlist handles login, CSRF toggle, duplicate requests and logout', async () => {
    const originalDocument = globalThis.document, originalFetch = globalThis.fetch;
    const calls = [];
    const company = { corp_code: '00000001', corp_name: 'Example', stock_code: '000001', is_active: true };
    let watched = [];
    let finishPost;
    globalThis.document = { querySelector: selector => ({ content: selector.includes('app-base-url') ? 'https://example.test/dev/' : 'csrf-value' }) };
    globalThis.fetch = async (url, options) => {
        calls.push({ url: String(url), options });
        if (options.method === 'POST') {
            await new Promise(resolve => { finishPost = resolve; });
            watched = [company];
        }
        return { ok: true, json: async () => ({ companies: watched }) };
    };
    const user = ref(null);
    const scope = effectScope();
    try {
        const watchlist = scope.run(() => exports.useWatchlist(user, async () => {}));
        assert.deepEqual(watchlist.companies.value, []);
        user.value = { id: 1, name: 'User', email: 'user@example.test' };
        await settle();
        assert.equal(watchlist.loaded.value, true);
        const first = watchlist.toggle(company, false);
        await watchlist.toggle(company, false);
        assert.equal(calls.filter(call => call.options.method === 'POST').length, 1);
        assert.equal(calls.at(-1).url, 'https://example.test/dev/api/watchlist/00000001');
        assert.equal(calls.at(-1).options.headers['X-CSRF-TOKEN'], 'csrf-value');
        finishPost(); await first;
        assert.deepEqual(watchlist.companies.value, [company]);
        user.value = null;
        assert.deepEqual(watchlist.companies.value, []);
        assert.equal(watchlist.loaded.value, false);
    } finally {
        scope.stop(); globalThis.document = originalDocument; globalThis.fetch = originalFetch;
    }
});
