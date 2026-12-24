import { test, expect } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import { homedir } from 'node:os';
import { join } from 'node:path';

test.use({ trace: 'off', screenshot: 'off' });
test('개발 임시 관리자에서 검색과 상세 상태를 복원한다', async ({ page }) => {
    test.skip(process.env.FINANCE_INSIGHT_LIVE_TEMP_ACCOUNT !== '1');
    test.setTimeout(90000);
    const origin = 'https://canghun13.alwaysdata.net', prefix = '/finance-insight-dev/';
    const email = 'admin-state-test-' + randomBytes(12).toString('hex') + '@example.test';
    const password = 'Ab9' + randomBytes(20).toString('hex');
    let registered = false, id = 0, granted = false;
    const ssh = (command: string) => spawnSync('ssh', ['-i', join(homedir(), '.ssh', 'laravel_deploy'), '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', 'canghun13@ssh-canghun13.alwaysdata.net', command], { encoding: 'utf8' });
    await page.route('**/*', async route => {
        const url = new URL(route.request().url()), method = route.request().method();
        if (url.origin !== origin || !url.pathname.startsWith(prefix)) return route.abort();
        if (!['GET', 'HEAD'].includes(method) && !((url.pathname === prefix + 'api/register' && method === 'POST') || (url.pathname === prefix + 'api/account' && method === 'DELETE'))) return route.abort();
        return route.continue();
    });
    try {
        await page.goto(origin + prefix + '?view=admin');
        const registration = await page.evaluate(async ({ email, password }) => {
            const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
            const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content;
            const response = await fetch(new URL('api/register', base), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ name: '임시 관리자 검증', email, password, password_confirmation: password }) });
            const data = await response.json(); return { status: response.status, id: data.user?.id };
        }, { email, password });
        registered = registration.status === 201; id = registration.id; expect(registered).toBeTruthy(); expect(Number.isSafeInteger(id)).toBeTruthy();
        const guard = Buffer.from("<?php if (getcwd() !== '/home/canghun13/finance-insight-dev') exit(1); require 'vendor/autoload.php'; $app = require 'bootstrap/app.php'; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); if (Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName() !== 'canghun13_finance_insight_dev' || Illuminate\\Support\\Facades\\DB::table('users')->where('is_admin', true)->count() < 1) exit(2);").toString('base64');
        const role = ssh('cd -P /home/canghun13/finance-insight-dev && echo ' + guard + ' | base64 -d | php && php artisan admin:role grant ' + email);
        expect(role.status, '임시 관리자 권한 설정').toBe(0); granted = true;
        await page.reload();
        await page.getByRole('button', { name: '회원 관리', exact: true }).click();
        await page.getByLabel('이름 또는 이메일').fill(email);
        await page.locator('.admin-filters').getByRole('button', { name: '검색', exact: true }).click();
        await expect(page.getByText('검색 결과 1명')).toBeVisible();
        await page.getByRole('button', { name: '상세', exact: true }).click();
        await expect(page.getByText('회원 상세 #' + id)).toBeVisible();
        await page.reload();
        await expect(page.getByLabel('이름 또는 이메일')).toHaveValue(email);
        await expect(page.getByText('회원 상세 #' + id)).toBeVisible();
        await page.getByRole('button', { name: '활동 기록', exact: true }).click();
        await page.goBack();
        await expect(page.getByText('회원 상세 #' + id)).toBeVisible();
        await page.setViewportSize({ width: 390, height: 844 });
        await expect(page.getByText('회원 상세 #' + id)).toBeVisible();
    } finally {
        if (registered) {
            const deleted = await page.evaluate(async password => {
                const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
                const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content;
                return (await fetch(new URL('api/account', base), { method: 'DELETE', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ current_password: password, confirmation: '탈퇴' }) })).status;
            }, password);
            expect(deleted, '임시 계정 정리').toBe(200);
        }
        if (granted && Number.isSafeInteger(id) && id > 0) {
            const php = `<?php if (getcwd() !== '/home/canghun13/finance-insight-dev') exit(1); require 'vendor/autoload.php'; $app = require 'bootstrap/app.php'; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); if (Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName() !== 'canghun13_finance_insight_dev') exit(2); Illuminate\\Support\\Facades\\DB::table('admin_activities')->whereNull('actor_id')->where('target_id', ${id})->where('action', 'grant_admin')->delete();`;
            const encoded = Buffer.from(php).toString('base64');
            expect(ssh('cd -P /home/canghun13/finance-insight-dev && echo ' + encoded + ' | base64 -d | php').status, '임시 활동 기록 정리').toBe(0);
        }
    }
});
