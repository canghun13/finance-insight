import { test, expect } from './fixtures';

test('발견 실행의 응답과 불일치 집계를 표시한다', async ({ page }) => {
    await page.route('**/api/**', async route => {
        const path = new URL(route.request().url()).pathname;
        if (path.endsWith('/api/session')) return route.fulfill({ json: { user: { id: 1, name: '관리자', email: 'admin@example.test', is_admin: true } } });
        if (path.endsWith('/api/admin/financial-automation')) return route.fulfill({ json: { enabled: false, resource_error: null, resources: {}, thresholds: {}, jobs: { data: [], total: 0, current_page: 1, last_page: 1 }, discovery: { runs: [{ id: 1, window_start: '2025-04-01', window_end: '2025-04-07', detail_type: 'A003', status: 'completed', response_count: 4, duplicate_count: 1, mismatch_count: 1, candidate_count: 1, held_count: 2 }], events: [], targets: [] } } });
        return route.abort();
    });
    await page.goto('./?view=admin&admin_tab=financial-automation');
    await expect(page.getByText(/응답 4 · 중복 1 · 유형 불일치 1 · 후보 1 · 보류 2/)).toBeVisible();
});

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

test('보류된 기업별 실행의 재개 결과를 표시한다', async ({ page }) => {
    let resumed = false;
    await page.route('**/api/**', async route => {
        const path = new URL(route.request().url()).pathname;
        if (path.endsWith('/api/session')) return route.fulfill({ json: { user: { id: 1, name: '관리자', email: 'admin@example.test', is_admin: true } } });
        if (path.endsWith('/api/admin/financial-automation/discovery/7/resume') && route.request().method() === 'PATCH') { resumed = true; return route.fulfill({ json: { message: '기업별 수집을 재개 대기 상태로 변경했습니다.' } }); }
        if (path.endsWith('/api/admin/financial-automation')) return route.fulfill({ json: { enabled: true, resource_error: null, resources: {}, thresholds: {}, jobs: { data: [], total: 0, current_page: 1, last_page: 1 }, discovery: { runs: [], events: [], targets: [{ id: 1, corp_name: '테스트 기업', year: 2025, report: '11013', status: resumed ? 'running' : 'held', run_id: 7, run_status: resumed ? 'paused' : 'interrupted', processed: 0, target_limit: 1 }] } } });
        if (path.endsWith('/api/watchlist')) return route.fulfill({ json: { data: [] } });
        return route.abort();
    });
    await page.goto('./?view=admin&admin_tab=financial-automation');
    await page.getByRole('button', { name: '실행 재개' }).click();
    await expect(page.getByText('기업별 수집을 재개 대기 상태로 변경했습니다.')).toBeVisible();
    await expect(page.getByRole('button', { name: '실행 재개' })).toHaveCount(0);
});

test('재개 가능 조건과 중복 요청 방지 및 오류를 표시한다', async ({ page }) => {
    let enabled = false;
    let runStatus = 'interrupted';
    let requests = 0;
    let release: () => void = () => {};
    const pending = new Promise<void>(resolve => { release = resolve; });
    await page.route('**/api/**', async route => {
        const path = new URL(route.request().url()).pathname;
        if (path.endsWith('/api/session')) return route.fulfill({ json: { user: { id: 1, name: '관리자', email: 'admin@example.test', is_admin: true } } });
        if (path.endsWith('/api/admin/financial-automation/discovery/7/resume') && route.request().method() === 'PATCH') {
            requests++;
            await pending;
            return route.fulfill({ status: 422, json: { errors: { run: ['재개할 수 없는 실행입니다.'] } } });
        }
        if (path.endsWith('/api/admin/financial-automation')) return route.fulfill({ json: { enabled, resource_error: null, resources: {}, thresholds: {}, jobs: { data: [], total: 0, current_page: 1, last_page: 1 }, discovery: { runs: [], events: [], targets: [{ id: 1, corp_name: '테스트 기업', year: 2025, report: '11013', status: 'held', run_id: 7, run_status: runStatus, processed: 0, target_limit: 1 }] } } });
        if (path.endsWith('/api/watchlist')) return route.fulfill({ json: { data: [] } });
        return route.abort();
    });
    await page.goto('./?view=admin&admin_tab=financial-automation');
    const button = page.getByRole('button', { name: '실행 재개' });
    await expect(page.getByText('테스트 기업')).toBeVisible();
    await expect(button).toHaveCount(0);
    enabled = true;
    runStatus = 'completed';
    await page.reload();
    await expect(page.getByText('테스트 기업')).toBeVisible();
    await expect(button).toHaveCount(0);
    runStatus = 'interrupted';
    await page.reload();
    await expect(button).toBeEnabled();
    await button.click();
    await expect(button).toBeDisabled();
    expect(requests).toBe(1);
    release();
    await expect(page.getByText('재개할 수 없는 실행입니다.')).toBeVisible();
    await expect(button).toBeEnabled();
    expect(requests).toBe(1);
});

test('계정 저장 공간 추정과 보고서 실패 원인을 표시한다', async ({ page }) => {
    let failed = false;
    await page.route('**/api/**', async route => {
        const path = new URL(route.request().url()).pathname;
        if (path.endsWith('/api/session')) return route.fulfill({ json: { user: { id: 1, name: '관리자', email: 'admin@example.test', is_admin: true } } });
        if (path.endsWith('/api/admin/financial-automation')) return route.fulfill({ json: {
            enabled: false, resource_error: failed ? 'quota_unknown' : null,
            resources: { quota_free_bytes: failed ? null : 104857600, quota_report: failed ? { status: 'failed', error: 'database_measurement' } : { status: 'valid', used_bytes: 209715200, correction_bytes: 67108864, measured_at: 1760000000 } },
            thresholds: { quota_free_bytes: 157286400 }, jobs: { data: [], total: 0, current_page: 1, last_page: 1 }, discovery: null,
        } });
        if (path.endsWith('/api/watchlist')) return route.fulfill({ json: { data: [] } });
        return route.abort();
    });
    await page.goto('./?view=admin&admin_tab=financial-automation');
    await expect(page.getByText(/계정 사용량 추정: 200 MiB/)).toBeVisible();
    await expect(page.getByText(/보정: 64 MiB/)).toBeVisible();
    await expect(page.getByText(/보고서: 유효/)).toBeVisible();
    failed = true;
    await page.reload();
    await expect(page.getByText(/계정 사용량 보고서 확인 필요/)).toBeVisible();
    await expect(page.getByText(/MariaDB 측정 실패/)).toBeVisible();
});
