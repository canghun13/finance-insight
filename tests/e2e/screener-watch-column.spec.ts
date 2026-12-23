import { test, expect } from './fixtures';

test('스크리너 관심 열은 별만 표시하고 비로그인 시 로그인 창을 연다', async ({ page }, testInfo) => {
    await page.goto('./?view=screener');
    for (const mode of ['annual', 'quarter']) {
        await page.getByRole('combobox', { name: '기간', exact: true }).selectOption(mode);
        await page.getByLabel('사업연도').fill('2025');
        if (mode === 'quarter') await page.getByRole('combobox', { name: '분기', exact: true }).selectOption('3');
        await page.getByRole('button', { name: '조회', exact: true }).click();
        const table = page.getByLabel('스크리너 결과 가로 스크롤');
        const star = table.getByRole('button', { name: /관심기업 등록 로그인/ }).first();
        await expect(star).toBeVisible({ timeout: 20000 });
        await expect(star).toHaveText('☆');
        const button = (await star.boundingBox())!;
        expect(button.width).toBeGreaterThanOrEqual(44);
        expect(button.height).toBeGreaterThanOrEqual(44);
        const head = (await table.getByRole('columnheader', { name: '관심', exact: true }).boundingBox())!;
        expect(Math.abs((head.x + head.width / 2) - (button.x + button.width / 2))).toBeLessThan(2);
        await page.screenshot({ path: testInfo.outputPath(`${mode}.png`), fullPage: true });
        await star.click();
        await expect(page.getByRole('dialog')).toBeVisible();
        await page.keyboard.press('Escape');
    }
});
