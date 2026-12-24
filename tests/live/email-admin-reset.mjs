import { chromium } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import { homedir } from 'node:os';
import { join } from 'node:path';
import { readFileSync, writeFileSync } from 'node:fs';
import { allowedLiveRequest, liveOrigin, livePrefix } from '../../scripts/live-test-policy.mjs';

const file = 'storage/email-live-state.key';
function crypt(value, decrypt = false) {
    const script = decrypt ? "Add-Type -AssemblyName System.Security; $b=[Convert]::FromBase64String([Console]::In.ReadToEnd()); [Console]::Out.Write([Text.Encoding]::UTF8.GetString([Security.Cryptography.ProtectedData]::Unprotect($b,$null,[Security.Cryptography.DataProtectionScope]::CurrentUser)))" : "Add-Type -AssemblyName System.Security; $b=[Text.Encoding]::UTF8.GetBytes([Console]::In.ReadToEnd()); [Console]::Out.Write([Convert]::ToBase64String([Security.Cryptography.ProtectedData]::Protect($b,$null,[Security.Cryptography.DataProtectionScope]::CurrentUser)))";
    const result = spawnSync('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command', script], { input: value, encoding: 'utf8' });
    if (result.status !== 0 || !result.stdout) throw new Error('암호화 상태 처리 실패');
    return result.stdout;
}
const state = JSON.parse(crypt(readFileSync(file, 'utf8'), true));
if (state.email !== 'canghun13+finance-test@gmail.com' || !state.created || state.newPassword || state.adminMailAttempted || state.adminEmail) throw new Error('테스트 계정 또는 관리자 요청 상태가 올바르지 않습니다.');
state.adminEmail = 'automation-' + randomBytes(16).toString('hex') + '@example.test';
state.adminPassword = 'Ab9' + randomBytes(20).toString('hex');
writeFileSync(file, crypt(JSON.stringify(state)));
const run = php => spawnSync('ssh', ['-i', process.env.FINANCE_INSIGHT_SSH_KEY || join(homedir(), '.ssh', 'laravel_deploy'), '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', 'canghun13@ssh-canghun13.alwaysdata.net', 'cd -P /home/canghun13/finance-insight-dev && php'], { input: php, encoding: 'utf8' });
const guard = `<?php if (getcwd() !== '/home/canghun13/finance-insight-dev') exit(1); require 'vendor/autoload.php'; $app=require 'bootstrap/app.php'; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); if (config('database.default') !== 'mysql' || Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName() !== 'canghun13_finance_insight_dev') exit(2); `;
const make = run(guard + `$target=App\\Models\\User::where('email','${state.email}')->firstOrFail(); if (App\\Models\\User::where('email','${state.adminEmail}')->exists() || App\\Models\\User::where('is_admin',true)->count()<1) exit(3); $u=App\\Models\\User::create(['name'=>'자동화 임시 관리자','email'=>'${state.adminEmail}','password'=>'${state.adminPassword}']); App\\Services\\Administration::changeRole($u->email,true); echo json_encode(['admin'=>$u->id,'target'=>$target->id]);`);
if (make.status !== 0) throw new Error('임시 관리자 생성 실패; 암호화된 상태를 보존했습니다.');
const ids = JSON.parse(make.stdout);
if (!Number.isSafeInteger(ids.admin) || !Number.isSafeInteger(ids.target)) throw new Error('임시 ID 확인 실패');
state.adminId = ids.admin; state.targetId = ids.target;
writeFileSync(file, crypt(JSON.stringify(state)));
let browser;
try {
    browser = await chromium.launch({ channel: 'msedge', headless: true });
    const context = await browser.newContext({ baseURL: liveOrigin + livePrefix, serviceWorkers: 'block' });
    await context.route('**/*', async route => {
        const request = route.request();
        const allowedAdmin = request.method() === 'PATCH' && new URL(request.url()).origin === liveOrigin && new URL(request.url()).pathname === livePrefix + 'api/admin/users/' + ids.target + '/password-reset';
        if (!allowedAdmin && !allowedLiveRequest(request.url(), request.method())) return route.abort();
        try { const response = await route.fetch({ maxRedirects: 0 }); if (response.status() >= 300 && response.status() < 400) return route.abort(); return route.fulfill({ response }); } catch { return route.abort().catch(() => {}); }
    });
    const page = await context.newPage(); await page.goto('./');
    state.adminMailAttempted = true;
    writeFileSync(file, crypt(JSON.stringify(state)));
    const result = await page.evaluate(async ({ adminEmail, adminPassword, targetId, adminId }) => {
        const base = document.querySelector('meta[name="app-base-url"]').content, meta = document.querySelector('meta[name="csrf-token"]');
        const call = (path, method, body) => fetch(new URL(path, base), { method, credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': meta.content }, ...(body ? { body: JSON.stringify(body) } : {}) });
        const login = await call('api/login', 'POST', { email: adminEmail, password: adminPassword }); const data = await login.json(); if (data.csrf_token) meta.content = data.csrf_token;
        if (!login.ok || data.user?.id !== adminId || !data.user?.is_admin) return { login: login.status };
        const sent = await call('api/admin/users/' + targetId + '/password-reset', 'PATCH', { current_password: adminPassword });
        const audit = await call('api/admin/activities', 'GET'); const events = await audit.json();
        return { login: login.status, mail: sent.status, activity: events.data?.some(item => item.actor_id === adminId && item.target_id === targetId && item.action === 'password_reset_mail') };
    }, { adminEmail: state.adminEmail, adminPassword: state.adminPassword, targetId: ids.target, adminId: ids.admin });
    console.log(JSON.stringify(result));
    if (result.login !== 200 || result.mail !== 200 || !result.activity) throw new Error('관리자 메일 또는 이력 검증 실패; 재발송하지 마세요.');
} finally {
    if (browser) await browser.close();
    const cleanup = run(guard + `$u=App\\Models\\User::where('id',${ids.admin})->where('email','${state.adminEmail}')->firstOrFail(); if ($u->is_admin) App\\Services\\Administration::changeRole($u->email,false); $u->delete(); Illuminate\\Support\\Facades\\DB::table('admin_activities')->where('actor_id',${ids.admin})->where('target_id',${ids.target})->where('action','password_reset_mail')->delete(); Illuminate\\Support\\Facades\\DB::table('admin_activities')->whereNull('actor_id')->where('target_id',${ids.admin})->whereIn('action',['grant_admin','revoke_admin'])->delete(); if (App\\Models\\User::where('id',${ids.admin})->exists() || Illuminate\\Support\\Facades\\DB::table('admin_activities')->where('actor_id',${ids.admin})->exists()) exit(4);`);
    if (cleanup.status !== 0) throw new Error('임시 관리자 정리 실패; 암호화 상태를 보존했습니다.');
    delete state.adminEmail; delete state.adminPassword; delete state.adminId;
    writeFileSync(file, crypt(JSON.stringify(state)));
    console.log('임시 관리자와 관련 이력 정리 완료');
}
