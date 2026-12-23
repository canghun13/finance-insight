import { test, expect } from './fixtures';

test('모바일 검색과 비로그인 계정 메뉴', async ({ page, isMobile }, testInfo) => {
    test.skip(!isMobile, '모바일 헤더');
    await page.goto('./?view=companies');
    const search = page.getByRole('button', { name: '기업 검색 열기' });
    await expect(page.locator('#header-company-search')).toBeHidden();
    await search.click();
    await expect(page.locator('#header-company-search')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(search).toBeFocused();
    await expect(page.locator('#header-company-search')).toBeHidden();
    await page.getByLabel('계정 메뉴').click();
    await expect(page.getByRole('button', { name: '로그인', exact: true })).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('guest-header.png') });
    await page.getByRole('heading', { name: '기업 검색', exact: true }).click();
    await expect(page.locator('.account-dropdown')).toBeHidden();
});

test('관리자 모바일 메뉴와 고정 헤더', async ({ page, isMobile }, testInfo) => {
    await page.route('**/api/session', route => route.fulfill({ json: { user: { id: 1, name: '관리자', is_admin: true } } }));
    await page.route('**/api/watchlist', route => route.fulfill({ json: { companies: [] } }));
    await page.goto('./?view=screener');
    const header = page.locator('.topbar');
    await page.evaluate(() => window.scrollTo(0, 500));
    await expect.poll(async () => Math.round((await header.boundingBox())!.y)).toBe(0);
    if (isMobile) {
        const menu = page.getByLabel('계정 메뉴');
        await menu.click();
        const admin = page.locator('.account-dropdown').getByRole('button', { name: '관리자' });
        await expect(admin).toBeVisible();
        await expect(admin).toBeInViewport();
        const unobscured = await admin.evaluate(el => { const r = el.getBoundingClientRect(); return el.contains(document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2)); });
        expect(unobscured).toBe(true);
        await expect(page.locator('.account-dropdown').getByRole('button', { name: '계정 관리' })).toBeVisible();
        await expect(page.locator('.account-dropdown').getByRole('button', { name: '로그아웃' })).toBeVisible();
        await page.screenshot({ path: testInfo.outputPath('admin-header.png') });
        await page.keyboard.press('Escape');
        await expect(page.locator('.account-dropdown')).toBeHidden();
    }
});

test('연간과 분기 필터 그룹 내부 여백', async ({ page }, testInfo) => {
    await page.goto('./?view=screener');
    await page.getByText('재무 조건 설정').click();
    for (const mode of ['annual', 'quarter']) {
        await page.getByRole('combobox', { name: '기간', exact: true }).selectOption(mode);
        const group = page.getByRole('group', { name: '매출액 (원)' });
        const box = (await group.boundingBox())!;
        const input = (await group.getByLabel('최소').boundingBox())!;
        expect(input.x - box.x).toBeGreaterThanOrEqual(10);
        expect(input.y - box.y).toBeGreaterThanOrEqual(10);
        await group.screenshot({ path: testInfo.outputPath(`${mode}.png`) });
    }
});
