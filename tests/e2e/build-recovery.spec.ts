import { test, expect } from '@playwright/test';
import { readFileSync, mkdtempSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { build } from 'vite';
import ts from 'typescript';

const source = readFileSync('resources/js/buildRecovery.ts', 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText.replace(/^export /gm, '');

test('isolated missing lazy asset offers manual recovery without losing input', async ({ page }) => {
    let loads = 0;
    await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/site/') {
            loads++;
            return route.fulfill({ contentType: 'text/html', body: `<meta name="app-base-url" content="https://fixture.invalid/site/"><script type="module" src="/site/build/assets/app-${loads === 1 ? 'old' : 'new'}.js"></script><dialog id="editor"><label>Draft<input id="draft"></label></dialog>` });
        }
        if (url.pathname.endsWith('/manifest.json')) return route.fulfill({ json: { 'resources/js/app.ts': { file: 'assets/app-new.js' } } });
        if (/\/app-(old|new)\.js$/.test(url.pathname)) return route.fulfill({ contentType: 'text/javascript', body: '' });
        return route.fulfill({ status: 404, body: '' });
    });
    await page.goto('https://fixture.invalid/site/?tab=1#section');
    await page.addScriptTag({ type: 'module', content: `${compiled}\ninstallBuildRecovery();` });
    await page.locator('#editor').evaluate((dialog: HTMLDialogElement) => dialog.showModal());
    await page.locator('#draft').fill('작성 중인 내용');
    await page.evaluate(async () => {
        try { await import(/* @vite-ignore */ String('/site/build/assets/lazy-missing.js')); }
        catch (error) { const event = new Event('vite:preloadError') as Event & { payload?: unknown }; event.payload = error; window.dispatchEvent(event); }
    });
    await expect(page.getByRole('alert')).toContainText('작성 중인 내용을');
    await expect(page.locator('#draft')).toHaveValue('작성 중인 내용');
    expect(page.url()).toBe('https://fixture.invalid/site/?tab=1#section');
    expect(loads).toBe(1);
    await page.evaluate(() => { const event = new Event('vite:preloadError') as Event & { payload?: unknown }; event.payload = new Error('https://fixture.invalid/site/build/assets/lazy-missing.js'); window.dispatchEvent(event); });
    await expect(page.getByRole('alert')).toHaveCount(1);
    await page.getByRole('button', { name: '새로고침' }).click();
    await expect.poll(() => loads).toBe(2);
    expect(page.url()).toBe('https://fixture.invalid/site/?tab=1#section');
    await expect(page.locator('script[src$="app-new.js"]')).toHaveCount(1);
});

test('real Vite preload error from an isolated missing chunk offers recovery', async ({ page }) => {
    const dir = mkdtempSync(join(tmpdir(), 'vite-recovery-'));
    try {
        const recovery = resolve('resources/js/buildRecovery.ts').replaceAll('\\', '/');
        writeFileSync(join(dir, 'entry.js'), `import { installBuildRecovery } from ${JSON.stringify(recovery)}; installBuildRecovery(); document.querySelector('#load').addEventListener('click', () => import('./lazy.js'));`);
        writeFileSync(join(dir, 'lazy.js'), 'export const lazy = true;');
        await build({ configFile: false, root: dir, logLevel: 'silent', build: { outDir: 'dist', manifest: true, rollupOptions: { input: join(dir, 'entry.js') } } });
        const manifest = JSON.parse(readFileSync(join(dir, 'dist', '.vite', 'manifest.json'), 'utf8'));
        const entry = manifest['entry.js'].file as string;
        const entryBody = readFileSync(join(dir, 'dist', entry));
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            if (url.pathname === '/site/') return route.fulfill({ contentType: 'text/html', body: `<meta name="app-base-url" content="https://fixture.invalid/site/"><button id="load">Load</button><input id="draft"><script type="module" src="/site/build/${entry}"></script>` });
            if (url.pathname === `/site/build/${entry}`) return route.fulfill({ contentType: 'text/javascript', body: entryBody });
            if (url.pathname.endsWith('/manifest.json')) return route.fulfill({ json: { 'resources/js/app.ts': { file: 'assets/app-new.js' } } });
            return route.fulfill({ status: 404, body: '' });
        });
        await page.goto('https://fixture.invalid/site/?state=kept');
        await page.locator('#draft').fill('unsaved');
        await page.locator('#load').click();
        await expect(page.getByRole('alert')).toContainText('새 버전');
        await expect(page.locator('#draft')).toHaveValue('unsaved');
        expect(page.url()).toBe('https://fixture.invalid/site/?state=kept');
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});
