import { test, expect } from './fixtures';
import { readFile } from 'node:fs/promises';

test('개발 사이트 저장 재무 스크리너와 실제 CSV', async ({ page }) => {
    await page.goto('./?view=screener');
    await page.getByLabel('사업연도').fill('2025');
    await page.getByRole('button', { name: '조회', exact: true }).click();
    const table = page.getByLabel('스크리너 결과 가로 스크롤');
    await expect(table.getByRole('row').nth(1)).toBeVisible({ timeout: 20000 });
    const pending = page.waitForEvent('download');
    await page.getByRole('button', { name: '전체 결과 CSV 다운로드' }).click();
    const download = await pending;
    const bytes = await readFile(await download.path());
    expect(bytes.subarray(0, 3).equals(Buffer.from([0xef, 0xbb, 0xbf]))).toBe(true);
    expect(bytes.length).toBeGreaterThan(100);
});
