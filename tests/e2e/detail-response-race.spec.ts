import { test, expect } from './fixtures';
import type { Page, Route } from '@playwright/test';

const meta = { fetched_at: '2025-01-01T00:00:00Z', stale: false };
const companies = {
    '00126380': { corp_code: '00126380', corp_name: 'Old Company', stock_code: '000001' },
    '00164779': { corp_code: '00164779', corp_name: 'New Company', stock_code: '000002' },
};

// Simulate a transport that completes even after abort, to exercise the
// sequence guards as well as the normal AbortController cancellation.
async function ignoreApiAbort(page: Page) {
    await page.addInitScript(() => {
        const original = window.fetch.bind(window);
        window.fetch = (input, init) => original(input, init ? { ...init, signal: undefined } : init);
    });
}

function gate() {
    let release!: () => void, started!: () => void, finished!: () => void;
    const wait = new Promise<void>(resolve => { release = resolve; });
    const seen = new Promise<void>(resolve => { started = resolve; });
    const done = new Promise<void>(resolve => { finished = resolve; });
    return { release, seen, done, async hold(route: Route, payload: unknown) {
        started();
        await wait;
        try { await route.fulfill({ json: payload }); } finally { finished(); }
    } };
}

function statement(label: string) {
    return { meta, data: [{ sj_div: 'BS', account_id: null, account_nm: label, account_detail: null, currency: 'KRW', thstrm_amount: '123', frmtrm_amount: null }] };
}

async function mockApi(page: Page, delayed: ReturnType<typeof gate>, mode: 'company' | 'conditions') {
    await page.route('**/api/**', async route => {
        const url = new URL(route.request().url()), path = url.pathname;
        if (path.endsWith('/companies/search')) return route.fulfill({ json: { data: [companies['00164779']] } });
        if (path.endsWith('/financial-statements')) {
            const old = mode === 'company' ? path.includes('/00126380/') : url.searchParams.get('year') === '2024' && url.searchParams.get('scope') === 'CFS';
            if (old) return delayed.hold(route, statement('Old result'));
            return route.fulfill({ json: statement(mode === 'company' ? 'Current result' : `Current ${url.searchParams.get('year')} ${url.searchParams.get('scope')}`) });
        }
        if (path.endsWith('/financial-trends')) return route.fulfill({ json: { data: [] } });
        const code = Object.keys(companies).find(key => path.endsWith('/' + key)) as keyof typeof companies | undefined;
        if (code) return route.fulfill({ json: { company: companies[code], data: null, meta } });
        if (path.endsWith('/session')) return route.fulfill({ json: { user: null } });
        return route.fulfill({ json: { data: [], pagination: { total_count: 0, total_page: 0 }, meta } });
    });
}

test('late previous company statement cannot replace the selected company', async ({ page, isMobile }) => {
    const delayed = gate();
    await ignoreApiAbort(page);
    await mockApi(page, delayed, 'company');
    await page.goto('./?company=00126380&year=2025');
    await delayed.seen;
    if (isMobile) await page.getByRole('button', { name: '기업 검색 열기' }).click();
    await page.getByRole('combobox', { name: '기업명 또는 종목코드 검색' }).filter({ visible: true }).fill('New');
    await page.getByRole('option', { name: /New Company/ }).click();
    await expect(page.locator('#company-title')).toHaveText('New Company');
    await expect(page.locator('.statements-panel')).toContainText('Current result');
    delayed.release();
    await delayed.done;
    await page.waitForTimeout(200);
    await expect(page.locator('.statements-panel')).toContainText('Current result');
    await expect(page.locator('.statements-panel')).not.toContainText('Old result');
});

test('late previous year and scope statement cannot replace current conditions', async ({ page }) => {
    const delayed = gate();
    await ignoreApiAbort(page);
    await mockApi(page, delayed, 'conditions');
    await page.goto('./?company=00126380&year=2024&scope=CFS');
    await delayed.seen;
    await page.locator('.financial-controls select').nth(0).selectOption('2025');
    await page.locator('.financial-controls select').nth(2).selectOption('OFS');
    await expect(page.locator('.statements-panel')).toContainText('Current 2025 OFS');
    delayed.release();
    await delayed.done;
    await page.waitForTimeout(200);
    await expect(page.locator('.statements-panel')).toContainText('Current 2025 OFS');
    await expect(page.locator('.statements-panel')).not.toContainText('Old result');
    await expect(page.locator('.financial-controls select').nth(0)).toHaveValue('2025');
    await expect(page.locator('.financial-controls select').nth(2)).toHaveValue('OFS');
});
