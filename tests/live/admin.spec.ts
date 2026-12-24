import { test, expect } from './fixtures';

test('실제 임시 관리자의 검색·상세·이력 복원', async ({ page, adminAccount }) => {
    await page.goto('./?view=admin');
    await page.getByRole('button', { name: '회원 관리', exact: true }).click();
    await page.getByLabel('이름 또는 이메일').fill(adminAccount.email);
    await page.locator('.admin-filters').getByRole('button', { name: '검색', exact: true }).click();
    await expect(page.getByText('검색 결과 1명')).toBeVisible();
    await page.getByRole('button', { name: '상세', exact: true }).click();
    await expect(page.locator('.admin-detail')).toBeVisible();
    await page.reload();
    await expect(page.getByLabel('이름 또는 이메일')).toHaveValue(adminAccount.email);
    await expect(page.locator('.admin-detail')).toBeVisible();
    await page.getByRole('button', { name: '활동 기록', exact: true }).click();
    await page.goBack();
    await expect(page.locator('.admin-detail')).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.locator('.admin-detail')).toBeVisible();
});

test('실제 임시 회원의 정지·해제와 활동 기록', async ({ page, targetAccount }) => {
    await page.goto('./?view=admin');
    await page.getByRole('button', { name: '회원 관리', exact: true }).click();
    await page.getByLabel('이름 또는 이메일').fill(targetAccount.email);
    await page.locator('.admin-filters').getByRole('button', { name: '검색', exact: true }).click();
    await expect(page.getByText('검색 결과 1명')).toBeVisible();
    await page.getByRole('button', { name: '상세', exact: true }).click();
    await expect(page.getByText('회원 상세 #' + targetAccount.id)).toBeVisible();
    await page.getByRole('button', { name: '계정 정지', exact: true }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('처리 사유').fill('자동화 정지 검증');
    await dialog.getByRole('button', { name: '계정 정지 확인' }).click();
    await expect(page.getByRole('button', { name: '정지 해제', exact: true })).toBeVisible();
    await page.getByRole('button', { name: '정지 해제', exact: true }).click();
    await dialog.getByLabel('처리 사유').fill('자동화 해제 검증');
    await dialog.getByRole('button', { name: '정지 해제 확인' }).click();
    await expect(page.getByRole('button', { name: '계정 정지', exact: true })).toBeVisible();
    await expect(page.getByLabel('이름 또는 이메일')).toHaveValue(targetAccount.email);
    await page.getByRole('button', { name: '활동 기록', exact: true }).click();
    await expect(page.getByText('자동화 정지 검증')).toBeVisible();
    await expect(page.getByText('자동화 해제 검증')).toBeVisible();
});
