import { defineConfig, devices } from '@playwright/test';

const baseURL = 'https://canghun13.alwaysdata.net/finance-insight-dev/';
const channel = process.env.PLAYWRIGHT_CHANNEL || 'msedge';
if (!['msedge', 'chrome'].includes(channel)) throw new Error('PLAYWRIGHT_CHANNEL must be msedge or chrome.');

export default defineConfig({
    testDir: './tests/e2e',
    fullyParallel: true,
    retries: 0,
    reporter: [['list'], ['html', { open: 'never' }]],
    use: { baseURL, channel, trace: 'retain-on-failure', screenshot: 'only-on-failure', serviceWorkers: 'block' },
    projects: [
        { name: 'desktop-chromium', use: { ...devices['Desktop Chrome'] } },
        { name: 'mobile-chromium', use: { ...devices['Pixel 7'] } },
    ],
});
