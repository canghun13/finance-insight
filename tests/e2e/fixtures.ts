import { test as base, expect } from '@playwright/test';

const origin = 'https://canghun13.alwaysdata.net';
const prefix = '/finance-insight-dev/';

export const test = base.extend({
    page: async ({ page, context }, use, testInfo) => {
        const messages: string[] = [];
        page.on('console', message => { if (message.type() === 'error') messages.push('console: ' + message.text()); });
        page.on('pageerror', error => messages.push('pageerror: ' + error.message));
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
            await testInfo.attach('browser-errors', { body: messages.join('\n') || 'No browser console or page errors.', contentType: 'text/plain' });
        }
    },
});
export { expect };
