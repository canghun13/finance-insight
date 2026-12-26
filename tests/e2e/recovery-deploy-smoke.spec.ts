import { test, expect } from './fixtures';

test('개발 사이트의 새 빌드가 초기 화면을 표시한다', async ({ page }) => {
    // No API calls: this smoke test loads only the development page and assets.
    await page.route('**/api/**', route => route.abort());
    const errors: string[] = [];
    page.on('pageerror', () => errors.push('page error'));
    const response = await page.goto('./');
    expect(response?.status()).toBe(200);
    await expect(page.getByRole('heading', { name: '대시보드', exact: true })).toBeVisible();
    await expect(page.locator('script[type="module"][src*="/build/assets/"]')).toHaveCount(1);
    expect(errors).toEqual([]);
});
