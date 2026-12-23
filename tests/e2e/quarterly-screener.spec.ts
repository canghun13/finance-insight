import { test, expect } from './fixtures';
import { readFile } from 'node:fs/promises';

test('분기 스크리너의 조건과 전체 CSV를 유지한다', async ({ page, isMobile }, testInfo) => {
    let lastQuery = '';
    await page.route('**/api/financial-screener?*', route => route.fulfill({ json: {
        data: [], pagination: { page: 1, last_page: 1, total: 0 },
        coverage: { count: 0, active_companies: 1, incomplete: 0, oldest: null, newest: null, latest_run: null },
    } }));
    await page.route('**/api/quarterly-screener?*', route => {
        const query = new URL(route.request().url()).searchParams;
        lastQuery = query.toString();
        if (query.get('q') === '오류') return route.fulfill({ status: 500 });
        const absent = query.get('quarter') === '4';
        const noMatch = query.get('q') === '검색없음';
        return route.fulfill({ json: {
            data: absent || noMatch ? [] : [{ corp_code: '00000001', corp_name: '테스트기업', stock_code: '000001', currency: 'KRW', status: 'available', revenue: '9007199254740993.01', operating: '0', profit: null, roe: '1234' }],
            pagination: { page: Number(query.get('page') || 1), last_page: 2, total: absent || noMatch ? 0 : 2 }, coverage: { count: absent ? 0 : 2 },
        } });
    });
    await page.route('**/api/quarterly-screener/export?*', route => route.fulfill({
        status: 200, headers: { 'Content-Type': 'text/csv; charset=UTF-8' }, body: "\ufeff기업명,금액\r\n테스트기업,'9007199254740993.01\r\n다른기업,0\r\n",
    }));
    await page.goto('./');
    if (isMobile) await page.getByRole('button', { name: '메뉴 열기' }).click();
    await page.getByRole('navigation', { name: '주 메뉴' }).getByRole('link', { name: '재무 스크리너', exact: true }).click();
    await page.getByRole('combobox', { name: '기간', exact: true }).selectOption('quarter');
    await page.getByLabel('사업연도').fill('2025');
    await page.getByRole('combobox', { name: '분기', exact: true }).selectOption('3');
    await page.getByRole('combobox', { name: '실적 기준', exact: true }).selectOption('cumulative');
    await page.getByRole('combobox', { name: '재무제표', exact: true }).selectOption('OFS');
    await page.getByRole('textbox', { name: '기업명 또는 종목코드', exact: true }).fill('테스트');
    await page.getByRole('combobox', { name: '정렬 기준', exact: true }).selectOption('revenue');
    await page.getByText('재무 조건 설정').click();
    await page.getByRole('group', { name: '매출액 (원)' }).getByLabel('최소').fill('9007199254740993.01');
    await page.getByRole('button', { name: '조회', exact: true }).click();
    await expect(page.getByRole('table')).toContainText('9,007,199,254,740,993.01');
    const scroller = page.getByLabel('스크리너 결과 가로 스크롤');
    await expect(page.getByText('표를 좌우로 스크롤해 더 많은 항목을 확인하세요.')).toBeVisible();
    const description = page.locator('#screener-table-description');
    await expect(description).toContainText('3분기');
    const before = (await description.boundingBox())!;
    expect(before.x).toBeGreaterThanOrEqual(0);
    expect(before.x + before.width).toBeLessThanOrEqual(page.viewportSize()!.width);
    expect(await scroller.evaluate(element => { element.scrollLeft = element.scrollWidth; return element.scrollLeft; })).toBeGreaterThan(0);
    expect((await description.boundingBox())!.x).toBe(before.x);
    await page.screenshot({ path: testInfo.outputPath('quarterly-scrolled.png'), fullPage: true });
    expect(new URLSearchParams(lastQuery).get('revenue_min')).toBe('9007199254740993.01');
    expect(new URLSearchParams(lastQuery).get('basis')).toBe('cumulative');
    expect(new URLSearchParams(lastQuery).get('scope')).toBe('OFS');
    await page.getByRole('button', { name: '다음', exact: true }).click();
    await expect.poll(() => new URLSearchParams(lastQuery).get('page')).toBe('2');
    const pending = page.waitForEvent('download');
    await page.getByRole('button', { name: '전체 결과 CSV 다운로드' }).click();
    const download = await pending;
    const bytes = await readFile(await download.path());
    expect(bytes.subarray(0, 3).equals(Buffer.from([0xef, 0xbb, 0xbf]))).toBe(true);
    expect(bytes.toString('utf8')).toContain("'9007199254740993.01");
    expect(bytes.toString('utf8')).toContain('다른기업,0');
    await page.getByRole('combobox', { name: '분기', exact: true }).selectOption('4');
    await page.getByRole('button', { name: '조회', exact: true }).click();
    await expect(page.getByText('선택한 연도와 재무제표의 수집 자료가 없습니다.')).toBeVisible();
    await page.getByRole('combobox', { name: '분기', exact: true }).selectOption('3');
    await page.getByRole('textbox', { name: '기업명 또는 종목코드', exact: true }).fill('검색없음');
    await page.getByRole('button', { name: '조회', exact: true }).click();
    await expect(page.getByText('조건에 맞는 기업이 없습니다.')).toBeVisible();
    await page.getByRole('textbox', { name: '기업명 또는 종목코드', exact: true }).fill('오류');
    await page.getByRole('button', { name: '조회', exact: true }).click();
    await expect(page.getByRole('alert').filter({ hasText: '조회할 수 없습니다' })).toBeVisible();
    await page.getByRole('button', { name: '초기화', exact: true }).click();
    await expect(page.getByRole('combobox', { name: '기간', exact: true })).toHaveValue('annual');
});

