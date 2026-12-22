import { test, expect } from './fixtures';

test('비교 조건을 새로고침과 직접 접근에서 복원한다', async ({ page }) => {
    let selectionRequests = 0;
    await page.route('**/api/companies/compare-selection?*', route => {
        selectionRequests++;
        return route.fulfill({ json: { data: [{ corp_code: '00126380', corp_name: '삼성전자', stock_code: '005930' }, { corp_code: '00164779', corp_name: 'SK하이닉스', stock_code: '000660' }] } });
    });
    await page.route('**/api/companies/*/quarterly-trends?*', route => route.fulfill({ json: { data: [] } }));
    await page.goto('./?view=compare&compare_codes=00126380%2C00164779&compare_mode=quarter&compare_scope=OFS&compare_year=2025&compare_basis=cumulative&compare_metric=roe');
    await expect(page.getByRole('heading', { name: '분기 재무 추이 비교' })).toBeVisible();
    await expect(page.getByRole('list', { name: '선택한 기업' })).toContainText('삼성전자');
    await expect(page.getByRole('list', { name: '선택한 기업' })).toContainText('SK하이닉스');
    await expect(page.getByLabel('재무제표')).toHaveValue('OFS');
    await expect(page.getByLabel('사업연도')).toHaveValue('2025');
    await expect(page.getByLabel('실적 기준')).toHaveValue('cumulative');
    await expect(page.getByLabel('표시 지표')).toHaveValue('roe');
    await page.getByLabel('표시 지표').selectOption('profit');
    await expect.poll(() => new URL(page.url()).searchParams.get('compare_metric')).toBe('profit');
    await page.reload();
    await expect(page.getByLabel('표시 지표')).toHaveValue('profit');
    expect(selectionRequests).toBe(2);
});
