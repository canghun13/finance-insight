import { test as base, expect } from '@playwright/test';

const origin = 'https://canghun13.alwaysdata.net';
const prefix = '/finance-insight-dev/';
const apiFamilies = new Set(['admin', 'account', 'session', 'login', 'register', 'logout', 'companies', 'watchlist', 'watchlist-groups', 'watchlist-disclosures', 'screener-presets', 'comparison-presets', 'financial-screener', 'quarterly-screener', 'disclosures']);
function apiFamily(url: URL): string {
    const family = url.pathname.slice((prefix + 'api/').length).split('/')[0] ?? '';
    return apiFamilies.has(family) ? family : 'other';
}

export const test = base.extend({
    page: async ({ page, context }, use, testInfo) => {
        const messages: string[] = [];
        // Never record URLs, query strings, bodies, headers, cookies, or console text.
        // Even an exception or browser console message may contain credentials.
        page.on('console', message => { if (message.type() === 'error') messages.push('console error (content omitted)'); });
        page.on('pageerror', () => messages.push('uncaught page error (content omitted)'));
        page.on('requestfailed', request => {
            const url = new URL(request.url());
            if (url.origin === origin && url.pathname.startsWith(prefix + 'api/')) {
                const failure = request.failure()?.errorText ?? '';
                const code = /^net::ERR_[A-Z_]+$/.test(failure) ? failure : 'unknown';
                messages.push('API request failed: ' + request.method() + ' ' + apiFamily(url) + ' ' + code);
            }
        });
        page.on('response', response => {
            const url = new URL(response.url());
            if (url.origin === origin && url.pathname.startsWith(prefix + 'api/') && response.status() >= 400) {
                messages.push('API response: ' + response.request().method() + ' ' + apiFamily(url) + ' HTTP ' + response.status());
            }
        });
        await context.route('**/*', async route => {
            const request = route.request();
            const url = new URL(request.url());
            if (url.origin !== origin || !url.pathname.startsWith(prefix) || !['GET', 'HEAD'].includes(request.method())) {
                await route.abort();
                return;
            }
            // Do not follow redirects: an allowed development URL must not
            // redirect a browser or API request onto a production path.
            try {
                const response = await route.fetch({ maxRedirects: 0 });
                if (response.status() >= 300 && response.status() < 400) {
                    await route.abort();
                    return;
                }
                await route.fulfill({ response });
            } catch {
                await route.abort().catch(() => {});
            }
        });
        await use(page);
        if (testInfo.status !== testInfo.expectedStatus) {
            await testInfo.attach('browser-errors', { body: messages.slice(-100).join('\n') || 'No browser or API errors recorded.', contentType: 'text/plain' });
            try {
                const screenshot = await page.screenshot({
                    fullPage: false,
                    mask: [page.locator('input, textarea, select, .admin-page, .account-page, .auth-dialog, .auth-notice, .desktop-account, .mobile-account')],
                });
                await testInfo.attach('masked-screen', { body: screenshot, contentType: 'image/png' });
            } catch { /* The page may already have closed. */ }
        }
    },
});
export { expect };
