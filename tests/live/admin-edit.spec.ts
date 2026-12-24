import { type Locator } from '@playwright/test';
import { test, expect } from './fixtures';

async function secret(input: Locator, value: string) {
    await input.evaluate((element: HTMLInputElement, password) => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(element, password);
        element.dispatchEvent(new Event('input', { bubbles: true }));
    }, value);
}

test('실제 관리자 회원 수정·권한·세션·삭제와 이력', async ({ page, adminAccount, targetAccount }) => {
    test.setTimeout(120000);
    const changedEmail = targetAccount.email.replace('@', '-edited@');
    await page.goto('./?view=admin');
    await page.getByRole('button', { name: '회원 관리', exact: true }).click();
    await page.getByLabel('이름 또는 이메일').fill('automation-');
    await page.locator('.admin-filters').getByRole('button', { name: '검색', exact: true }).click();
    const row = page.locator('.admin-member-group').filter({ hasText: targetAccount.email });
    await row.getByRole('button', { name: '상세', exact: true }).click();
    const detail = page.locator('.admin-detail');
    await detail.getByLabel('회원 이름').fill('자동화 수정 회원');
    await detail.getByLabel('회원 이메일').fill(changedEmail);
    await secret(detail.getByLabel('관리자 비밀번호'), adminAccount.password);
    await detail.getByRole('button', { name: '정보 저장' }).click();
    await expect(page.getByText('회원 정보를 수정했습니다.')).toBeVisible();
    await expect(detail.getByLabel('회원 이메일')).toHaveValue(changedEmail);

    await detail.getByRole('button', { name: '관리자 권한 부여' }).click();
    let dialog = page.getByRole('dialog', { name: '회원 권한 변경' });
    await secret(dialog.getByLabel('관리자 비밀번호'), adminAccount.password);
    await dialog.getByRole('button', { name: '확인' }).click();
    await expect(detail.getByRole('button', { name: '관리자 권한 회수' })).toBeVisible();
    const checkSession = () => targetAccount.page.evaluate(async () => {
        const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
        return (await fetch(new URL('api/me', base), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })).status;
    });
    expect(await checkSession()).toBe(401);
    const login = await targetAccount.page.evaluate(async ({ email, password }) => {
        const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
        const session = await fetch(new URL('api/session', base), { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        const token = (await session.json()).csrf_token;
        return (await fetch(new URL('api/login', base), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ email, password }) })).status;
    }, { email: changedEmail, password: targetAccount.password });
    expect(login).toBe(200);
    await detail.getByRole('button', { name: '관리자 권한 회수' }).click();
    dialog = page.getByRole('dialog', { name: '회원 권한 변경' });
    await secret(dialog.getByLabel('관리자 비밀번호'), adminAccount.password);
    await dialog.getByRole('button', { name: '확인' }).click();
    await expect(detail.getByRole('button', { name: '관리자 권한 부여' })).toBeVisible();
    expect(await checkSession()).toBe(401);
    await detail.getByRole('button', { name: '회원 삭제' }).click();
    dialog = page.getByRole('dialog', { name: '회원 삭제' });
    await secret(dialog.getByLabel('관리자 비밀번호'), adminAccount.password);
    await dialog.getByRole('button', { name: '확인' }).click();
    await expect(page.getByText('회원을 삭제했습니다.')).toBeVisible();
    await page.getByRole('button', { name: '활동 기록', exact: true }).click();
    for (const name of ['회원 정보 수정', '관리자 부여', '관리자 회수', '회원 삭제']) {
        await expect(page.locator('.admin-activity').filter({ hasText: '#' + targetAccount.id }).filter({ hasText: name })).toHaveCount(1);
    }
});
