import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';

const source = await readFile(new URL('../../resources/js/buildRecovery.ts', import.meta.url), 'utf8');
const code = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { hasNewEntry, installBuildRecovery } = await import(`data:text/javascript;base64,${Buffer.from(code).toString('base64')}`);
const base = 'https://example.test/site/';
const old = base + 'build/assets/app-old.js';
const manifest = file => ({ 'resources/js/app.ts': { file } });

test('recognizes only a same-origin changed entry', () => {
    globalThis.window = { location: { href: base, origin: 'https://example.test' } };
    assert.equal(hasNewEntry(old, manifest('assets/app-new.js'), base), true);
    assert.equal(hasNewEntry(old, manifest('assets/app-old.js'), base), false);
    assert.equal(hasNewEntry(old, manifest('../other.js'), base), false);
    assert.equal(hasNewEntry(old, manifest('assets/app-new.js'), 'https://evil.test/'), false);
    assert.equal(hasNewEntry(old, {}, base), false);
});

test('network errors and unchanged builds do not reload; new build offers one manual recovery', async () => {
    let listener, reloads = 0, response = null, calls = 0, assetStatus = 404;
    const children = [];
    const createElement = () => ({ children: [], setAttribute() {}, append(...nodes) { this.children.push(...nodes); }, addEventListener(type, callback) { if (type === 'click') this.click = callback; } });
    globalThis.window = { location: { href: base + '?tab=1#section', origin: 'https://example.test', reload() { reloads++; } }, addEventListener(type, callback) { if (type === 'vite:preloadError') listener = callback; }, setTimeout, clearTimeout };
    Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true });
    globalThis.document = { querySelector(selector) { return selector.startsWith('meta') ? { content: base } : selector.startsWith('dialog') ? null : { src: old }; }, createElement, body: { append(element) { children.push(element); } } };
    globalThis.fetch = async (_url, options) => { calls++; if (response === null) throw new Error('offline'); if (options.method === 'HEAD') return { status: assetStatus }; return { ok: true, json: async () => response }; };
    installBuildRecovery();
    const settle = () => new Promise(resolve => setTimeout(resolve, 10));
    const event = { payload: new Error('Failed to fetch dynamically imported module: https://example.test/site/build/assets/lazy-old.js') };
    listener(event); await settle();
    assert.equal(children.length, 0);
    response = manifest('assets/app-new.js'); assetStatus = 503; listener(event); await settle();
    assert.equal(children.length, 0);
    assetStatus = 404;
    response = manifest('assets/app-old.js'); listener(event); await settle();
    assert.equal(children.length, 0);
    response = manifest('assets/app-new.js'); listener(event); listener(event); await settle();
    assert.equal(children.length, 1);
    assert.equal(reloads, 0);
    assert.equal(calls, 6);
    listener(event); await settle();
    assert.equal(children.length, 1);
    children[0].children[1].click();
    assert.equal(reloads, 1);
    assert.equal(window.location.href, base + '?tab=1#section');
});
