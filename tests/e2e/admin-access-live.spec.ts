import { test, expect } from '@playwright/test';
import { randomBytes } from 'node:crypto';

test.use({ trace: 'off', screenshot: 'off' });
test('개발 임시 일반 회원의 관리자 접근을 차단한다', async ({ page }) => {
    test.skip(process.env.FINANCE_INSIGHT_LIVE_TEMP_ACCOUNT !== '1');
    const origin = 'https://canghun13.alwaysdata.net', prefix = '/finance-insight-dev/';
    const email = 'admin-access-test-' + randomBytes(12).toString('hex') + '@example.test';
    const password = 'Ab9' + randomBytes(20).toString('hex');
    let registered = false;
    await page.route('**/*', async route => {
        const url = new URL(route.request().url()), method = route.request().method();
        if (url.origin !== origin || !url.pathname.startsWith(prefix)) return route.abort();
        if (!['GET', 'HEAD'].includes(method) && !((url.pathname === prefix + 'api/register' && method === 'POST') || (url.pathname === prefix + 'api/account' && method === 'DELETE'))) return route.abort();
        return route.continue();
    });
    try {
        await page.goto(origin + prefix + '?view=admin');
        const status = await page.evaluate(async ({ email, password }) => {
            const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
            const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content;
            return (await fetch(new URL('api/register', base), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ name: '임시 검증', email, password, password_confirmation: password }) })).status;
        }, { email, password });
        registered = status === 201; expect(status).toBe(201);
        await page.reload();
        await expect(page.getByText('관리자만 접근할 수 있습니다.')).toBeVisible();
        const forbidden = await page.evaluate(async () => {
            const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
            return (await fetch(new URL('api/admin/users', base), { credentials: 'same-origin', headers: { Accept: 'application/json' } })).status;
        });
        expect(forbidden).toBe(403);
    } finally {
        if (registered) {
            const status = await page.evaluate(async password => {
                const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
                const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content;
                return (await fetch(new URL('api/account', base), { method: 'DELETE', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ current_password: password, confirmation: '탈퇴' }) })).status;
            }, password);
            expect(status, '임시 계정 정리').toBe(200);
        }
    }
});
