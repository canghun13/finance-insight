import { test, expect } from './fixtures';

test('기업 상세 제목과 액션 및 계정 보조 정보가 올바르게 표시된다', async ({ page }, testInfo) => {
    await page.route('**/api/**', async route => {
        const path = new URL(route.request().url()).pathname;
        const meta = { fetched_at: '2025-01-01T00:00:00Z', stale: false };
        if (path.endsWith('/financial-statements')) return route.fulfill({ json: { meta, data: [
            { sj_div: 'BS', account_nm: '현금', account_detail: '-', currency: 'KRW', thstrm_amount: '0', frmtrm_amount: null },
            { sj_div: 'BS', account_nm: '자본금', account_detail: '보통주', currency: 'KRW', thstrm_amount: '100', frmtrm_amount: '90' },
        ] } });
        if (path.endsWith('/financial-trends')) return route.fulfill({ json: { data: [] } });
        if (path.endsWith('/session')) return route.fulfill({ json: { user: null } });
        if (path.endsWith('/00126380')) return route.fulfill({ json: { company: { corp_code: '00126380', corp_name: '테스트기업', stock_code: '005930' }, data: null, meta } });
        return route.fulfill({ json: { data: [], pagination: { total_count: 0, total_page: 0 }, meta } });
    });
    await page.goto('./?company=00126380');
    const section = page.locator('.statements-panel');
    await expect(section.getByText('현금', { exact: true })).toBeVisible();
    await expect(section.getByRole('row').filter({ hasText: '현금' }).locator('small')).toHaveCount(0);
    await expect(section.getByRole('row').filter({ hasText: '현금' })).toContainText('0');
    await expect(section.getByRole('row').filter({ hasText: '현금' })).toContainText('—');
    await expect(section.getByText('보통주')).toBeVisible();
    for (const [heading, button] of [['연간 재무 추이', '재무 추이 CSV 다운로드'], ['전체 재무제표', '전체 재무제표 CSV 다운로드']]) {
        const title = page.getByRole('heading', { name: heading, exact: true });
        const action = page.getByRole('button', { name: button, exact: true });
        expect((await action.boundingBox())!.y).toBeGreaterThan((await title.boundingBox())!.y);
    }
    await page.screenshot({ path: testInfo.outputPath('company-detail.png'), fullPage: true });
});
