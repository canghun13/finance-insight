import { test, expect } from './fixtures';

test('실제 스크리너의 태블릿·모바일 조회 도구 접근', async ({ page, account }) => {
    void account;
    await page.goto('./?view=screener');
    for (const width of [768, 390]) {
        await page.setViewportSize({ width, height: 900 });
        await expect(page.getByRole('heading', { name: '재무 스크리너', exact: true })).toBeVisible();
        const year = page.getByLabel('사업연도');
        await expect(year).toBeVisible();
        await year.focus();
        await expect(year).toBeFocused();
        await expect(page.getByRole('button', { name: '조회', exact: true })).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    }
});
