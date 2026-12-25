import { test, expect } from './fixtures';

test('수집 현황과 상세, 필터 및 탐색 상태를 복원한다', async ({ page }, testInfo) => {
    const job = { id: 17, year: 2025, report: '11013', status: 'paused', run_id: 20, attempts: 1, krx_listed_only: true, error_code: 'database_full', processed: 100, success: 95, missing: 3, failed: 2, last_run_at: '2026-01-01 12:00:00', available_at: null };
    await page.route('**/api/**', async route => {
        const url = new URL(route.request().url());
        if (route.request().method() !== 'GET') return route.abort();
        if (url.pathname.endsWith('/api/session')) return route.fulfill({ json: { user: { id: 1, name: '관리자', email: 'admin@example.test', is_admin: true } } });
        if (url.pathname.endsWith('/api/admin/dashboard')) return route.fulfill({ json: { total: 1, active: 1, suspended: 0, recent: [] } });
        if (url.pathname.endsWith('/api/admin/financial-automation')) return route.fulfill({ json: { enabled: false, schedule: 'unknown', resource_error: 'database_full', resources: { filesystem_free_bytes: 104857600, database_bytes: 52428800, memory_bytes: 10485760, quota_free_bytes: null }, thresholds: { filesystem_free_bytes: 1048576, database_bytes: 50000000, memory_bytes: 104857600, quota_free_bytes: null }, jobs: { data: [job], total: 1, current_page: 1, last_page: 1 } } });
        if (url.pathname.endsWith('/api/admin/financial-automation/17')) return route.fulfill({ json: { job, run: { status: 'interrupted' }, failures: { data: [], current_page: 1, last_page: 1 } } });
        if (url.pathname.endsWith('/api/watchlist')) return route.fulfill({ json: { data: [] } });
        return route.abort();
    });
    await page.goto('./?view=admin&admin_tab=financial-automation');
    await expect(page.getByText('DB 용량 기준 초과').first()).toBeVisible();
    await expect(page.getByText('측정 불가')).toBeVisible();
    await page.getByRole('button', { name: '상세', exact: true }).click();
    await expect(page.getByText(/작업 #17/)).toBeVisible();
    await page.reload();
    await expect(page.getByText(/작업 #17/)).toBeVisible();
    const section = page.locator('.admin-panel').filter({ has: page.getByRole('heading', { name: '작업 목록' }) });
    await section.getByLabel('상태').selectOption('paused');
    await section.getByRole('button', { name: '검색' }).click();
    await expect(page).toHaveURL(/financial_status=paused/);
    await page.goBack();
    await expect(page.getByText(/작업 #17/)).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBeTruthy();
    if (testInfo.project.name === 'desktop-chromium') {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        for (const width of [1440, 768, 390]) {
            await page.setViewportSize({ width, height: 900 });
            await page.evaluate(() => window.scrollTo(0, 0));
            await page.screenshot({ path: testInfo.outputPath(`financial-${width}.png`), fullPage: true });
            const overflowing = await page.evaluate(() => Array.from(document.querySelectorAll('body *')).filter(el => el.getBoundingClientRect().right > innerWidth + 1).map(el => `${el.tagName}.${el.className}`).slice(0, 12));
            expect(overflowing, `overflow at ${width}px`).toEqual([]);
        }
    }
});
