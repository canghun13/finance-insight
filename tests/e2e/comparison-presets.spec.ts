import { test, expect } from './fixtures';

test('비교 조건 저장과 순서 복원 및 응답 유실 복구', async ({ page }) => {
    let presets: { id: number; name: string; version: number; conditions: object }[] = [];
    let lose = true;
    await page.route('**/api/**', async route => {
        const url = new URL(route.request().url()), path = url.pathname, method = route.request().method();
        if (path.endsWith('/api/session')) return route.fulfill({ json: { user: { id: 1, name: '테스트', email: 'test@example.test' } } });
        if (path.endsWith('/api/watchlist')) return route.fulfill({ json: { companies: [] } });
        if (path.endsWith('/api/comparison-presets') && method === 'GET') return route.fulfill({ json: { presets } });
        if (path.endsWith('/api/comparison-presets') && method === 'POST') {
            presets.push({ id: 1, version: 1, ...route.request().postDataJSON() });
            if (lose) { lose = false; return route.abort(); }
            return route.fulfill({ status: 201, json: { id: 1 } });
        }
        if (path.endsWith('/api/companies/compare-selection')) return route.fulfill({ json: { data: [{ corp_code: '00126380', corp_name: '삼성전자', stock_code: '005930' }, { corp_code: '00164779', corp_name: 'SK하이닉스', stock_code: '000660' }] } });
        if (path.includes('/quarterly-trends')) return route.fulfill({ json: { data: [] } });
        return route.abort();
    });
    await page.goto('./?view=compare&compare_codes=00164779%2C00126380&compare_mode=quarter&compare_scope=OFS&compare_year=2025&compare_basis=cumulative&compare_metric=roe');
    const companies = page.getByRole('list', { name: '선택한 기업' });
    await expect(companies.locator('li').first()).toContainText('SK하이닉스');
    await page.getByRole('button', { name: '조건 저장', exact: true }).click();
    await page.getByLabel('조건 이름').fill('분기 비교');
    await page.getByRole('button', { name: '저장', exact: true }).click();
    await expect(page.getByRole('option', { name: '분기 비교' })).toHaveCount(1);
    expect((presets[0]!.conditions as { codes: string[] }).codes).toEqual(['00164779', '00126380']);
    await expect(page.getByRole('alert').filter({ hasText: '다시 확인' })).toBeVisible();
    await page.getByLabel('저장된 비교 조건').selectOption('1');
    await page.getByLabel('표시 지표').selectOption('profit');
    await page.getByRole('button', { name: '불러오기', exact: true }).click();
    await expect(page.getByLabel('표시 지표')).toHaveValue('roe');
    await expect(companies.locator('li').first()).toContainText('SK하이닉스');
    await expect(page).toHaveURL(/compare_metric=roe/);
});
