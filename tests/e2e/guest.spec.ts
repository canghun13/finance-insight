import { test, expect } from './fixtures';

test('비로그인 대시보드와 주요 페이지 이동', async ({ page, isMobile }) => {
    await page.goto('./');
    await expect(page.getByRole('heading', { name: '대시보드', exact: true })).toBeVisible();
    if (isMobile) await page.getByLabel('계정 메뉴').click();
    await expect(page.getByRole('button', { name: '로그인', exact: true })).toBeVisible();
    if (isMobile) await page.getByLabel('계정 메뉴').click();
    for (const [label, heading] of [['기업 검색', '기업 검색'], ['기업 비교', '기업 비교'], ['재무 스크리너', '재무 스크리너'], ['공시정보', '공시정보']]) {
        if (isMobile) await page.getByRole('button', { name: '메뉴 열기' }).click();
        await page.getByRole('navigation', { name: '주 메뉴' }).getByRole('link', { name: label, exact: true }).click();
        await expect(page.getByRole('heading', { name: heading, exact: true }).first()).toBeVisible();
    }
});

test('기업 검색 결과에서 상세 화면을 연다', async ({ page, isMobile }) => {
    await page.goto('./');
    if (isMobile) await page.getByRole('button', { name: '메뉴 열기' }).click();
    await page.getByRole('navigation', { name: '주 메뉴' }).getByRole('link', { name: '기업 검색', exact: true }).click();
    await page.getByLabel('기업명 또는 종목코드', { exact: true }).fill('삼성전자');
    await page.getByRole('region', { name: '기업 검색 조건' }).getByRole('button', { name: '검색' }).click();
    await expect(page.getByText('삼성전자', { exact: true }).first()).toBeVisible({ timeout: 20000 });
    await page.getByText('삼성전자', { exact: true }).first().click();
    await expect(page.locator('#company-title')).toHaveText('삼성전자', { timeout: 20000 });
});
