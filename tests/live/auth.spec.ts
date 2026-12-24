import { test, expect } from './fixtures';

test('실제 신규 회원의 계정과 로그아웃 후 로그인', async ({ page, account }) => {
    await page.goto('./?view=account');
    await expect(page.getByRole('heading', { name: '계정 관리', exact: true })).toBeVisible();
    await page.locator('#account-name').fill('자동화 변경');
    await page.getByRole('button', { name: '변경사항 저장', exact: true }).click();
    await expect(page.getByText('계정 정보를 저장했습니다.')).toBeVisible();
    await page.reload();
    await expect(page.locator('#account-name')).toHaveValue('자동화 변경');
    await page.getByRole('button', { name: '로그아웃', exact: true }).click();
    await page.getByRole('button', { name: '로그인', exact: true }).first().click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('이메일', { exact: true }).fill(account.email);
    await dialog.locator('#auth-password').fill('InvalidPassword123');
    await dialog.getByRole('button', { name: '로그인', exact: true }).click();
    await expect(dialog.getByRole('alert')).toBeVisible();
    await dialog.locator('#auth-password').evaluate((element: HTMLInputElement, value) => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(element, value);
        element.dispatchEvent(new Event('input', { bubbles: true }));
    }, account.password);
    await dialog.getByRole('button', { name: '로그인', exact: true }).click();
    await expect(dialog).toHaveCount(0);
    await expect(page.getByRole('button', { name: '로그아웃', exact: true })).toBeVisible();
});
