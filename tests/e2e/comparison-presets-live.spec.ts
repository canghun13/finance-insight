import { test, expect } from '@playwright/test';
import { randomBytes } from 'node:crypto';

test.use({ trace: 'off', screenshot: 'off' });
test('개발 임시 계정의 비교 조건 저장과 복원', async ({ page }, info) => {
    test.skip(process.env.FINANCE_INSIGHT_LIVE_TEMP_ACCOUNT !== '1');
    test.setTimeout(90000);
    const origin = 'https://canghun13.alwaysdata.net', prefix = '/finance-insight-dev/';
    const email = 'comparison-test-' + randomBytes(12).toString('hex') + '@example.test';
    const password = 'Ab9' + randomBytes(20).toString('hex');
    let registered = false;
    page.on('response', async response => {
        if (!new URL(response.url()).pathname.endsWith('/financial-statements')) return;
        let code = '';
        if (!response.ok()) { const data = await response.json().catch(() => ({})); code = typeof data.error?.code === 'string' ? data.error.code : ''; }
        console.log('annual-response', response.status(), 'error-code', code || 'none', 'retry-after', response.headers()['retry-after'] || 'none');
    });
    page.on('requestfailed', request => {
        if (new URL(request.url()).pathname.endsWith('/financial-statements')) console.log('annual-request-failed', request.failure()?.errorText);
    });
    await page.route('**/*', async route => {
        const url = new URL(route.request().url()), method = route.request().method();
        if (url.origin !== origin || !url.pathname.startsWith(prefix)) return route.abort();
        if (!['GET', 'HEAD'].includes(method) && !((url.pathname === prefix + 'api/register' && method === 'POST') || (url.pathname === prefix + 'api/account' && method === 'DELETE') || (url.pathname.startsWith(prefix + 'api/comparison-presets') && ['POST', 'PUT', 'DELETE'].includes(method)))) return route.abort();
        return route.continue();
    });
    try {
        await page.goto(origin + prefix + '?view=compare');
        const status = await page.evaluate(async ({ email, password }) => {
            const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
            const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content;
            return (await fetch(new URL('api/register', base), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ name: '임시 비교 검증', email, password, password_confirmation: password }) })).status;
        }, { email, password });
        registered = status === 201; expect(status).toBe(201);
        await page.goto(origin + prefix + '?view=compare&compare_codes=00126380%2C00164779&compare_mode=quarter&compare_scope=CFS&compare_year=2025&compare_basis=quarter&compare_metric=revenue');
        await expect(page.getByRole('list', { name: '선택한 기업' }).locator('li')).toHaveCount(2);
        await page.getByRole('button', { name: '조건 저장', exact: true }).click();
        await page.getByLabel('조건 이름').fill('임시 비교');
        const saved = page.waitForResponse(r => r.url().endsWith('/api/comparison-presets') && r.request().method() === 'POST');
        await page.getByRole('button', { name: '저장', exact: true }).click();
        expect((await saved).status()).toBe(201);
        await expect(page.getByRole('option', { name: '임시 비교' })).toHaveCount(1);
        await page.reload();
        await page.getByLabel('저장된 비교 조건').selectOption({ label: '임시 비교' });
        await page.getByLabel('표시 지표').selectOption('profit');
        await page.getByRole('button', { name: '불러오기', exact: true }).click();
        await expect(page.getByLabel('표시 지표')).toHaveValue('revenue');
        await page.getByRole('button', { name: '조건 관리', exact: true }).click();
        page.once('dialog', dialog => dialog.accept('임시 변경'));
        await page.getByRole('button', { name: '이름 변경', exact: true }).click();
        await expect(page.getByRole('option', { name: '임시 변경' })).toHaveCount(1);
        await page.getByRole('button', { name: '연간', exact: true }).click();
        await page.getByRole('button', { name: '비교하기', exact: true }).click();
        await expect(page.getByText('2 / 2개 기업 완료')).toBeVisible({ timeout: 40000 });
        await expect(page.locator('.compare-status')).not.toContainText('조회 실패');
        for (const [label, width] of [['desktop', 1440], ['mobile', 390]] as const) {
            await page.setViewportSize({ width, height: 900 });
            await page.screenshot({ path: info.outputPath(label + '.png'), fullPage: true, animations: 'disabled' });
        }
        await page.getByRole('button', { name: '조건 저장', exact: true }).click();
        await page.getByLabel('조건 이름').fill('임시 연간');
        await page.getByRole('button', { name: '저장', exact: true }).click();
        await expect(page.getByRole('option', { name: '임시 연간' })).toHaveCount(1);
        await page.getByLabel('저장된 비교 조건').selectOption({ label: '임시 변경' });
        await page.getByRole('button', { name: '조건 관리', exact: true }).click();
        const overwritten = page.waitForResponse(r =>
            /\/api\/comparison-presets\/\d+$/.test(r.url()) &&
            r.request().method() === 'PUT'
        );
        await page.getByRole('button', { name: '덮어쓰기', exact: true }).click();
        expect((await overwritten).ok()).toBeTruthy();
        await expect(page.getByText('조건을 덮어썼습니다.', { exact: true })).toBeVisible();
        await page.getByRole('button', { name: '분기', exact: true }).click();
        await page.getByRole('button', { name: '불러오기', exact: true }).click();
        await expect(page).toHaveURL(/compare_mode=annual/);
        await expect(page.getByRole('list', { name: '선택한 기업' }).locator('li').first()).toContainText('삼성전자');
        await expect(page.getByText('2 / 2개 기업 완료')).toBeVisible({ timeout: 40000 });
        await page.getByRole('button', { name: '조건 관리', exact: true }).click();
        page.once('dialog', dialog => dialog.accept());
        await page.getByRole('button', { name: '삭제', exact: true }).click();
        await expect(page.getByRole('option', { name: '임시 변경' })).toHaveCount(0);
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
