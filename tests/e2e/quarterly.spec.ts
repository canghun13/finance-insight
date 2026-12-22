import { test, expect } from './fixtures';
import { readFile } from 'node:fs/promises';

test('분기 재무 추이에서 기간 기준을 전환한다', async ({ page }) => {
    await page.route('**/api/companies/*/quarterly-trends?*', route => route.fulfill({ json: {
        data: [{ year: 2025, quarter: 1, report: '11013', status: 'available', currency: 'KRW',
            period: { quarter_start: '2025-01-01', cumulative_start: '2025-01-01', end: '2025-03-31' },
            amounts: { quarter: { revenue: '9007199254740993' }, cumulative: { revenue: '9007199254740993' } },
            ratios_scaled_100: { quarter: {}, cumulative: {}, balance: {} } }],
    } }));
    await page.goto('./?company=00126380');
    await page.getByRole('button', { name: '분기', exact: true }).click();
    await expect(page.getByRole('heading', { name: '분기 재무 추이', exact: true })).toBeVisible();
    await expect(page.getByRole('table', { name: /회계기간과 원문 금액/ })).toContainText('9,007,199,254,740,993');
    await page.getByLabel('실적 기준').selectOption('cumulative');
    await expect(page.getByRole('button', { name: '분기 CSV 다운로드' })).toBeEnabled();
    const pendingDownload = page.waitForEvent('download');
    await page.getByRole('button', { name: '분기 CSV 다운로드' }).click();
    const download = await pendingDownload;
    expect(download.suggestedFilename()).toBe('quarterly-trends.csv');
    const bytes = await readFile(await download.path());
    expect(bytes.subarray(0, 3).equals(Buffer.from([0xef, 0xbb, 0xbf]))).toBe(true);
    expect(bytes.toString('utf8')).toContain("'9007199254740993");
    await expect(page.getByRole('button', { name: '재무 추이 CSV 다운로드' })).toHaveCount(0);
});

test('분기 기업 비교는 두 기업 선택을 안내한다', async ({ page, isMobile }) => {
    await page.goto('./');
    if (isMobile) await page.getByRole('button', { name: '메뉴 열기' }).click();
    await page.getByRole('navigation', { name: '주 메뉴' }).getByRole('link', { name: '기업 비교', exact: true }).click();
    await page.getByRole('button', { name: '분기', exact: true }).click();
    await expect(page.getByRole('heading', { name: '분기 재무 추이 비교' })).toBeVisible();
    await expect(page.getByText('비교할 기업을 2개 이상 선택해 주세요.')).toBeVisible();
    await expect(page.getByRole('button', { name: 'CSV 다운로드', exact: true })).toHaveCount(0);
});

test('기업별 기간·통화가 다르면 차트 제외와 표 원문을 유지한다', async ({ page, isMobile }) => {
    const companies = [
        { corp_code: '00000001', corp_name: '테스트하나', stock_code: '000001' },
        { corp_code: '00000002', corp_name: '테스트둘', stock_code: '000002' },
        { corp_code: '00000003', corp_name: '테스트셋', stock_code: '000003' },
    ];
    await page.route('**/api/companies/search?*', route => {
        const term = new URL(route.request().url()).searchParams.get('q');
        return route.fulfill({ json: { data: companies.filter(c => c.corp_name === term) } });
    });
    await page.route('**/api/companies/*/quarterly-trends?*', route => {
        const code = route.request().url().match(/companies\/(\d{8})/)?.[1];
        return route.fulfill({ json: { data: [
            { year: 2025, quarter: 4, report: '11011', status: 'available', currency: code === '00000002' ? 'USD' : 'KRW', source: 'derived_annual_minus_q3',
                period: { quarter_start: code === '00000003' ? '2025-07-01' : '2025-10-01', cumulative_start: '2025-01-01', end: '2025-12-31' },
                amounts: { quarter: { revenue: '9007199254740993' }, cumulative: { revenue: '10000000000000000' } }, ratios_scaled_100: { quarter: {}, cumulative: {}, balance: {} } },
            { year: 2024, quarter: 1, report: '11013', status: 'not_collected' },
            { year: 2026, quarter: 3, report: '11014', status: code === '00000002' ? 'calculation_unavailable' : 'available', currency: 'KRW',
                period: { quarter_start: '2026-07-01', cumulative_start: '2026-01-01', end: '2026-09-30' },
                amounts: { quarter: { revenue: code === '00000002' ? '104615483000000' : '195253209000000' }, cumulative: { revenue: '500626123000000' } }, ratios_scaled_100: { quarter: {}, cumulative: {}, balance: {} } },
        ] } });
    });
    await page.goto('./');
    if (isMobile) await page.getByRole('button', { name: '메뉴 열기' }).click();
    await page.getByRole('navigation', { name: '주 메뉴' }).getByRole('link', { name: '기업 비교', exact: true }).click();
    for (const company of companies) {
        await page.locator('#compare-company-search').fill(company.corp_name);
        await page.getByRole('option', { name: new RegExp(company.corp_name) }).click();
    }
    await page.getByRole('button', { name: '분기', exact: true }).click();
    await expect(page.getByText(/회계기간이나 통화가 다르거나/)).toBeVisible();
    await expect(page.getByRole('img', { name: /매출액 차트/ })).toHaveAttribute('data-chart-values', '[[null,null,195253209000000],[null,null,104615483000000],[null,null,195253209000000]]');
    const table = page.getByRole('table', { name: /회계기간과 원문 금액/ });
    await expect(table).toContainText('테스트둘');
    await expect(table).toContainText('9,007,199,254,740,993');
    await expect(table).toContainText('미수집');
    await page.getByLabel('실적 기준').selectOption('cumulative');
    await expect(table).toContainText('10,000,000,000,000,000');
    await expect(page.getByRole('button', { name: 'CSV 다운로드', exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: '연간', exact: true }).click();
    await expect(page.getByRole('heading', { name: '주요 재무지표 비교' })).toBeVisible();
    await expect(page.getByRole('button', { name: '비교하기' })).toBeVisible();
});

test('누락 분기와 계산 불가 스냅샷이 있어도 유효한 금액이 차트에 그려진다', async ({ page }) => {
    await page.route('**/api/companies/*/quarterly-trends?*', route => route.fulfill({ json: { data: [
        { year: 2025, quarter: 1, report: '11013', status: 'not_collected' },
        { year: 2026, quarter: 3, report: '11014', status: 'calculation_unavailable', currency: 'KRW',
          period: { quarter_start: '2026-07-01', cumulative_start: '2026-01-01', end: '2026-09-30' },
          amounts: { quarter: { revenue: '195253209000000' }, cumulative: { revenue: '500626123000000' } },
          ratios_scaled_100: { quarter: {}, cumulative: {}, balance: {} } },
    ] } }));
    await page.goto('./?company=00126380');
    await page.getByRole('button', { name: '분기', exact: true }).click();
    const canvas = page.getByRole('img', { name: /매출액 차트/ });
    await expect(canvas).toHaveAttribute('data-chart-values', '[[null,195253209000000]]');
    const pixels = await canvas.evaluate((element: HTMLCanvasElement) => {
        const image = element.getContext('2d')!.getImageData(0, 0, element.width, element.height).data;
        let nonTransparent = 0;
        for (let i = 3; i < image.length; i += 4) if (image[i] > 0) nonTransparent++;
        return nonTransparent;
    });
    expect(pixels).toBeGreaterThan(0);
    await expect(page.getByRole('table', { name: /회계기간과 원문 금액/ })).toContainText('지표 표시 가능');
    await page.getByLabel('실적 기준').selectOption('cumulative');
    await expect(canvas).toHaveAttribute('data-chart-values', '[[null,500626123000000]]');
});
