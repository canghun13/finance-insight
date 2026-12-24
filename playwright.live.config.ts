import { defineConfig, devices } from '@playwright/test';

const channel = process.env.PLAYWRIGHT_CHANNEL || 'msedge';
if (!['msedge', 'chrome'].includes(channel)) throw new Error('PLAYWRIGHT_CHANNEL must be msedge or chrome.');

export default defineConfig({
    testDir: './tests/live',
    workers: 1,
    fullyParallel: false,
    retries: 0,
    reporter: [['list']],
    use: {
        baseURL: 'https://canghun13.alwaysdata.net/finance-insight-dev/',
        channel, ...devices['Desktop Chrome'], serviceWorkers: 'block',
        trace: 'off', screenshot: 'off', video: 'off',
    },
});
