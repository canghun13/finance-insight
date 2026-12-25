import { test as base, expect, type Page } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import { homedir } from 'node:os';
import { join } from 'node:path';
import { allowedLiveRequest, liveOrigin as origin, livePrefix as prefix } from '../../scripts/live-test-policy.mjs';

type Account = { email: string; password: string };
type TargetAccount = Account & { id: number; page: Page };

function verifyTemporaryAccount(id: number, email: string): void {
    if (!Number.isSafeInteger(id) || id < 1 || !/^automation-[0-9a-f]{32}@example\.test$/.test(email)) throw new Error('인증할 임시 계정 확인 실패');
    const php = `<?php if (getcwd() !== '/home/canghun13/finance-insight-dev') exit(1); require 'vendor/autoload.php'; $app = require 'bootstrap/app.php'; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); if (config('database.default') !== 'mysql' || Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName() !== 'canghun13_finance_insight_dev') exit(2); $user = App\\Models\\User::where('id', ${id})->where('email', '${email}')->first(); if (! $user || $user->is_admin || $user->hasVerifiedEmail()) exit(3); $user->markEmailAsVerified(); if (! $user->fresh()->hasVerifiedEmail()) exit(4);`;
    const command = 'cd -P /home/canghun13/finance-insight-dev && echo ' + Buffer.from(php).toString('base64') + ' | base64 -d | php';
    const result = spawnSync('ssh', ['-i', process.env.FINANCE_INSIGHT_SSH_KEY || join(homedir(), '.ssh', 'laravel_deploy'), '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', 'canghun13@ssh-canghun13.alwaysdata.net', command], { encoding: 'utf8' });
    expect(result.status, '임시 계정 인증 준비').toBe(0);
}

export const test = base.extend<{ account: Account; adminAccount: Account; adminTargets: Set<number>; targetAccount: TargetAccount }>({
    adminTargets: async ({}, use) => { await use(new Set<number>()); },
    account: async ({ page, context, adminTargets }, use, testInfo) => {
        test.skip(process.env.FINANCE_INSIGHT_LIVE_TEMP_ACCOUNT !== '1', '실계정 테스트는 명시적으로 활성화해야 합니다.');
        testInfo.setTimeout(Math.max(testInfo.timeout, 120000));
        const account = { email: 'automation-' + randomBytes(16).toString('hex') + '@example.test', password: 'Ab9' + randomBytes(20).toString('hex') };
        let registered = false;
        const diagnostics: string[] = [];
        page.on('console', message => { if (message.type() === 'error') diagnostics.push('콘솔 오류 (내용 제외)'); });
        page.on('pageerror', () => diagnostics.push('페이지 오류 (내용 제외)'));
        page.on('requestfailed', request => {
            if (new URL(request.url()).origin === origin && new URL(request.url()).pathname.startsWith(prefix + 'api/')) diagnostics.push('API 요청 실패: ' + request.method());
        });
        page.on('response', response => {
            if (new URL(response.url()).origin === origin && new URL(response.url()).pathname.startsWith(prefix + 'api/') && response.status() >= 400) diagnostics.push('API 응답: ' + response.request().method() + ' HTTP ' + response.status());
        });
        await context.route('**/*', async route => {
            const request = route.request();
            const url = new URL(request.url());
            if (!allowedLiveRequest(request.url(), request.method(), adminTargets)) return route.abort();
            const path = url.pathname.slice(prefix.length);
            try {
                const response = await route.fetch({ maxRedirects: 0 });
                if (response.status() >= 300 && response.status() < 400) return route.abort();
                if (path === 'api/register' && request.method() === 'POST' && response.status() === 201) registered = true;
                return route.fulfill({ response });
            } catch { return route.abort().catch(() => {}); }
        });
        try {
            await page.goto('./?view=account');
            await page.getByRole('button', { name: '회원가입', exact: true }).click();
            const dialog = page.getByRole('dialog');
            await dialog.getByLabel('이름', { exact: true }).fill('자동화 임시 회원');
            await dialog.getByLabel('이메일', { exact: true }).fill(account.email);
            for (const selector of ['#auth-password', '#auth-confirmation']) {
                await dialog.locator(selector).evaluate((element: HTMLInputElement, value) => {
                    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(element, value);
                    element.dispatchEvent(new Event('input', { bubbles: true }));
                }, account.password);
            }
            const response = page.waitForResponse(r => new URL(r.url()).pathname === prefix + 'api/register' && r.request().method() === 'POST');
            await dialog.getByRole('button', { name: '회원가입', exact: true }).click();
            const result = await response;
            registered = result.status() === 201;
            expect(result.status(), '임시 회원가입 HTTP 상태').toBe(201);
            await expect(dialog).toHaveCount(0);
            // General feature tests use a verified disposable account. Email
            // verification tests use their independent unverified-account flow.
            const identity = await page.evaluate(async () => {
                const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
                const response = await fetch(new URL('api/session', base), { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                const data = await response.json();
                return { id: data.user?.id, email: data.user?.email };
            });
            if (identity.email !== account.email || !Number.isSafeInteger(identity.id) || identity.id < 1 || !/^automation-[0-9a-f]{32}@example\.test$/.test(account.email)) throw new Error('인증할 임시 계정 확인 실패');
            verifyTemporaryAccount(identity.id, account.email);
            await page.reload();
            const session = await page.evaluate(async () => {
                const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
                return (await (await fetch(new URL('api/session', base), { credentials: 'same-origin', headers: { Accept: 'application/json' } })).json()).user;
            });
            expect(session?.email).toBe(account.email);
            expect(session?.verification_pending).toBe(false);
            await use(account);
        } finally {
            if (testInfo.status !== testInfo.expectedStatus) {
                await testInfo.attach('safe-diagnostics', { body: diagnostics.slice(-100).join('\n') || '기록된 브라우저 또는 API 오류 없음', contentType: 'text/plain' });
                try {
                    const screenshot = await page.screenshot({ fullPage: false, mask: [page.locator('input, textarea, select, .admin-page, .account-page, .auth-dialog, .auth-notice, .desktop-account, .mobile-account, [role="alert"]')] });
                    await testInfo.attach('masked-screen', { body: screenshot, contentType: 'image/png' });
                } catch { /* The page may already have closed. */ }
            }
            if (registered) {
                const outcome = await page.evaluate(async ({ email, password }) => {
                    const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
                    const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
                    if (!base || !meta) return '설정 없음';
                    const call = (path: string, method: string, data?: object) => fetch(new URL(path, base), { method, credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': meta.content }, ...(data ? { body: JSON.stringify(data) } : {}) });
                    let session = await call('api/session', 'GET');
                    let payload = await session.json();
                    if (typeof payload.csrf_token === 'string') meta.content = payload.csrf_token;
                    if (!payload.user) {
                        const login = await call('api/login', 'POST', { email, password });
                        payload = await login.json();
                        if (!login.ok) return '정리용 로그인 실패';
                        if (typeof payload.csrf_token === 'string') meta.content = payload.csrf_token;
                    }
                    if (payload.user?.email !== email) return '정리 대상 불일치';
                    const deleted = await call('api/account', 'DELETE', { current_password: password, confirmation: '탈퇴' });
                    if (!deleted.ok) return '임시 계정 삭제 실패: HTTP ' + deleted.status;
                    payload = await deleted.json();
                    if (typeof payload.csrf_token === 'string') meta.content = payload.csrf_token;
                    const verifyLogin = await call('api/login', 'POST', { email, password });
                    if (verifyLogin.status !== 422) return '삭제 후 로그인 차단 확인 실패: HTTP ' + verifyLogin.status;
                    session = await call('api/session', 'GET');
                    payload = await session.json();
                    return session.ok && !payload.user ? '정리 완료' : '삭제 후 세션 확인 실패';
                }, account);
                expect(outcome, '임시 계정 정리 및 세션 확인').toBe('정리 완료');
            }
        }
    },
    adminAccount: async ({ account, page }, use) => {
        const identity = await page.evaluate(async () => {
            const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
            const response = await fetch(new URL('api/session', base), { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const data = await response.json();
            return { id: data.user?.id, email: data.user?.email };
        });
        if (identity.email !== account.email || !Number.isSafeInteger(identity.id) || identity.id < 1 || !/^automation-[0-9a-f]{32}@example\.test$/.test(account.email)) throw new Error('임시 관리자 대상 검증 실패');
        const phpBase = `<?php if (getcwd() !== '/home/canghun13/finance-insight-dev') exit(1); require 'vendor/autoload.php'; $app = require 'bootstrap/app.php'; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); if (config('database.default') !== 'mysql' || Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName() !== 'canghun13_finance_insight_dev') exit(2); $user = App\\Models\\User::where('id', ${identity.id})->where('email', '${account.email}')->first(); if (! $user) exit(3); `;
        const run = (php: string) => {
            const command = 'cd -P /home/canghun13/finance-insight-dev && echo ' + Buffer.from(php).toString('base64') + ' | base64 -d | php';
            return spawnSync('ssh', ['-i', process.env.FINANCE_INSIGHT_SSH_KEY || join(homedir(), '.ssh', 'laravel_deploy'), '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', 'canghun13@ssh-canghun13.alwaysdata.net', command], { encoding: 'utf8' });
        };
        try {
            const grant = run(phpBase + "if ($user->is_admin || App\\Models\\User::where('is_admin', true)->count() < 1) exit(4); App\\Services\\Administration::changeRole($user->email, true);");
            expect(grant.status, '임시 관리자 권한 부여').toBe(0);
            await page.reload();
            await use(account);
        } finally {
            const cleanup = run(phpBase + `if ($user->is_admin) App\\Services\\Administration::changeRole($user->email, false); Illuminate\\Support\\Facades\\DB::table('admin_activities')->whereNull('actor_id')->where('target_id', ${identity.id})->whereIn('action', ['grant_admin', 'revoke_admin'])->delete(); if (Illuminate\\Support\\Facades\\DB::table('admin_activities')->whereNull('actor_id')->where('target_id', ${identity.id})->whereIn('action', ['grant_admin', 'revoke_admin'])->exists()) exit(5);`);
            expect(cleanup.status, '임시 관리자 권한 및 활동 기록 정리').toBe(0);
        }
    },
    targetAccount: async ({ browser, adminAccount, page, adminTargets }, use) => {
        const target = { email: 'automation-' + randomBytes(16).toString('hex') + '@example.test', password: 'Ab9' + randomBytes(20).toString('hex'), id: 0 };
        const targetContext = await browser.newContext({ baseURL: origin + prefix, serviceWorkers: 'block' });
        const targetPage = await targetContext.newPage();
        let created = false;
        const adminId = await page.evaluate(async () => {
            const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
            const data = await (await fetch(new URL('api/session', base), { credentials: 'same-origin', headers: { Accept: 'application/json' } })).json();
            return data.user?.id;
        });
        if (!Number.isSafeInteger(adminId) || adminId < 1) throw new Error('임시 관리자 식별 실패');
        await targetContext.route('**/*', async route => {
            const request = route.request(), url = new URL(request.url()), path = url.pathname.slice(prefix.length);
            if (!allowedLiveRequest(request.url(), request.method())) return route.abort();
            if (!['GET', 'HEAD'].includes(request.method()) && ![['api/register', 'POST'], ['api/login', 'POST'], ['api/account', 'DELETE']].some(([p, m]) => p === path && m === request.method())) return route.abort();
            try {
                const response = await route.fetch({ maxRedirects: 0 });
                if (response.status() >= 300 && response.status() < 400) return route.abort();
                if (path === 'api/register' && response.status() === 201) created = true;
                return route.fulfill({ response });
            } catch { return route.abort().catch(() => {}); }
        });
        try {
            await targetPage.goto('./');
            const registration = await targetPage.evaluate(async ({ email, password }) => {
                const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!, base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
                const response = await fetch(new URL('api/register', base), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': meta.content }, body: JSON.stringify({ name: '자동화 대상 회원', email, password, password_confirmation: password }) });
                const data = await response.json(); if (typeof data.csrf_token === 'string') meta.content = data.csrf_token;
                return { status: response.status, id: data.user?.id, email: data.user?.email };
            }, target);
            if (registration.status !== 201 || registration.email !== target.email || !Number.isSafeInteger(registration.id) || registration.id < 1) throw new Error('임시 대상 회원 생성 확인 실패');
            target.id = registration.id; adminTargets.add(target.id);
            verifyTemporaryAccount(target.id, target.email);
            await use({ ...target, page: targetPage });
        } finally {
            if (created && target.id) {
                const status = await page.evaluate(async ({ id, password }) => {
                    const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content, token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content;
                    const endpoint = new URL('api/admin/users/' + id, base);
                    const read = await fetch(endpoint, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                    if (read.status === 404) return '삭제 완료';
                    if (!read.ok) return '대상 상태 확인 실패: HTTP ' + read.status;
                    const deleted = await fetch(endpoint, { method: 'DELETE', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ current_password: password, confirmation: '삭제' }) });
                    if (!deleted.ok) return '삭제 실패: HTTP ' + deleted.status;
                    return (await fetch(endpoint, { credentials: 'same-origin', headers: { Accept: 'application/json' } })).status === 404 ? '삭제 완료' : '삭제 확인 실패';
                }, { id: target.id, password: adminAccount.password });
                expect(status, '임시 회원 정리').toBe('삭제 완료');
                const php = `<?php if (getcwd() !== '/home/canghun13/finance-insight-dev') exit(1); require 'vendor/autoload.php'; $app = require 'bootstrap/app.php'; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); if (config('database.default') !== 'mysql' || Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName() !== 'canghun13_finance_insight_dev') exit(2); if (! App\\Models\\User::where('id', ${adminId})->where('email', '${adminAccount.email}')->exists() || App\\Models\\User::where('id', ${target.id})->exists()) exit(3); Illuminate\\Support\\Facades\\DB::table('admin_activities')->where('actor_id', ${adminId})->where('target_id', ${target.id})->delete(); if (Illuminate\\Support\\Facades\\DB::table('admin_activities')->where('actor_id', ${adminId})->where('target_id', ${target.id})->exists()) exit(4);`;
                const command = 'cd -P /home/canghun13/finance-insight-dev && echo ' + Buffer.from(php).toString('base64') + ' | base64 -d | php';
                const cleanup = spawnSync('ssh', ['-i', process.env.FINANCE_INSIGHT_SSH_KEY || join(homedir(), '.ssh', 'laravel_deploy'), '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', 'canghun13@ssh-canghun13.alwaysdata.net', command], { encoding: 'utf8' });
                expect(cleanup.status, '임시 회원 활동 기록 삭제').toBe(0);
                adminTargets.delete(target.id);
            } else if (created) {
                throw new Error('생성된 임시 회원 ID를 확인하지 못해 자동 정리를 중단했습니다.');
            }
            await targetContext.close();
        }
    },
});
export { expect };
