import { chromium } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import { existsSync, readFileSync, writeFileSync, unlinkSync } from 'node:fs';
import { allowedLiveRequest, liveOrigin, livePrefix } from '../../scripts/live-test-policy.mjs';

const stateFile = 'storage/email-live-state.key';
const email = 'canghun13+finance-test@gmail.com';
const operation = process.argv[2];
function crypt(value, decrypt = false) {
    const script = decrypt
        ? "Add-Type -AssemblyName System.Security; $b=[Convert]::FromBase64String([Console]::In.ReadToEnd()); [Console]::Out.Write([Text.Encoding]::UTF8.GetString([Security.Cryptography.ProtectedData]::Unprotect($b,$null,[Security.Cryptography.DataProtectionScope]::CurrentUser)))"
        : "Add-Type -AssemblyName System.Security; $b=[Text.Encoding]::UTF8.GetBytes([Console]::In.ReadToEnd()); [Console]::Out.Write([Convert]::ToBase64String([Security.Cryptography.ProtectedData]::Protect($b,$null,[Security.Cryptography.DataProtectionScope]::CurrentUser)))";
    const result = spawnSync('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command', script], { input: value, encoding: 'utf8' });
    if (result.status !== 0 || !result.stdout) throw new Error('로컬 보호 상태 처리 실패');
    return result.stdout;
}
if (!['start', 'check', 'cleanup', 'request-reset', 'set-password'].includes(operation)) throw new Error('사용법: start, check, cleanup, request-reset, set-password');
let state;
if (operation === 'start') {
    if (existsSync(stateFile)) throw new Error('기존 테스트 상태가 있습니다. 먼저 확인하거나 정리하세요.');
    state = { email, password: 'Ab9' + randomBytes(20).toString('hex'), created: false };
    writeFileSync(stateFile, crypt(JSON.stringify(state)), { flag: 'wx' });
} else {
    if (!existsSync(stateFile)) throw new Error('저장된 테스트 상태가 없습니다.');
    state = JSON.parse(crypt(readFileSync(stateFile, 'utf8'), true));
    if (state.email !== email) throw new Error('테스트 대상 불일치');
    if (!state.created) throw new Error('가입 성공을 확인하지 못했습니다. 기존 계정은 변경하지 않습니다.');
}
if (operation === 'set-password') {
    if (!state.resetRequested) throw new Error('재설정 요청 상태가 없습니다.');
    const password = (await new Promise(resolve => process.stdin.once('data', resolve))).toString().trim();
    if (!password) throw new Error('비밀번호가 없습니다.');
    state.newPassword = password;
    writeFileSync(stateFile, crypt(JSON.stringify(state)));
    console.log('암호화 상태 갱신 완료');
    process.exit(0);
}
if (operation === 'request-reset') {
    if (state.resetRequested) throw new Error('이미 재설정 메일을 요청했습니다. 자동 재발송하지 않습니다.');
    state.newPassword = 'Ab9' + randomBytes(20).toString('hex');
    state.resetRequested = true;
    writeFileSync(stateFile, crypt(JSON.stringify(state)));
}
const browser = await chromium.launch({ channel: 'msedge', headless: true });
const context = await browser.newContext({ baseURL: liveOrigin + livePrefix, serviceWorkers: 'block', ...(operation === 'check' && state.oldSession ? { storageState: state.oldSession } : {}) });
await context.route('**/*', async route => {
    const request = route.request();
    const resetRequest = operation === 'request-reset' && request.method() === 'POST' && new URL(request.url()).origin === liveOrigin && new URL(request.url()).pathname === livePrefix + 'api/forgot-password';
    if (!resetRequest && !allowedLiveRequest(request.url(), request.method())) return route.abort();
    try {
        const response = await route.fetch({ maxRedirects: 0 });
        if (new URL(request.url()).pathname === livePrefix + 'api/register' && request.method() === 'POST' && response.status() === 201) {
            state.created = true;
            writeFileSync(stateFile, crypt(JSON.stringify(state)));
        }
        if (response.status() >= 300 && response.status() < 400) return route.abort();
        return route.fulfill({ response });
    } catch { return route.abort().catch(() => {}); }
});
const page = await context.newPage();
try {
    const oldSessionStatus = operation === 'check' && state.oldSession ? (await context.request.get(liveOrigin + livePrefix + 'api/me', { headers: { Accept: 'application/json' }, maxRedirects: 0 })).status() : null;
    await page.goto('./');
    const result = await page.evaluate(async ({ operation, email, password, newPassword }) => {
        const base = document.querySelector('meta[name="app-base-url"]').content;
        const meta = document.querySelector('meta[name="csrf-token"]');
        const call = (path, method, body) => fetch(new URL(path, base), { method, credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': meta.content }, ...(body ? { body: JSON.stringify(body) } : {}) });
        let auth = await call(operation === 'start' ? 'api/register' : 'api/login', 'POST', operation === 'start' ? { name: '이메일 검증 임시 계정', email, password, password_confirmation: password } : { email, password });
        let data = await auth.json();
        if (data.csrf_token) meta.content = data.csrf_token;
        let usedNew = false;
        if (!auth.ok && operation !== 'start' && newPassword) {
            auth = await call('api/login', 'POST', { email, password: newPassword });
            data = await auth.json();
            if (data.csrf_token) meta.content = data.csrf_token;
            if (auth.ok) { password = newPassword; usedNew = true; }
        }
        if (!auth.ok) return { status: auth.status };
        if (data.user?.email !== email) return { status: 0 };
        if (operation === 'request-reset') return { status: (await call('api/forgot-password', 'POST', { email })).status };
        if (operation === 'cleanup') return { status: (await call('api/account', 'DELETE', { current_password: password, confirmation: '탈퇴' })).status };
        const watchlist = operation === 'check' ? (await call('api/watchlist', 'GET')).status : null;
        return { status: auth.status, sent: data.verification_mail_sent, pending: data.user?.verification_pending, watchlist, usedNew };
    }, { operation, email, password: state.password, newPassword: state.newPassword });
    console.log(JSON.stringify(result));
    if (oldSessionStatus !== null) console.log('이전 세션 HTTP ' + oldSessionStatus);
    if (operation === 'start' && result.status !== 201) throw new Error('가입 결과를 확인하세요. 자동 재발송하지 않습니다.');
    if (operation === 'cleanup' && result.status === 200) unlinkSync(stateFile);
    if (operation !== 'start' && result.status !== 200) throw new Error('요청 실패. 보관된 테스트 상태는 유지됩니다.');
    if (result.usedNew) { state.password = state.newPassword; delete state.newPassword; writeFileSync(stateFile, crypt(JSON.stringify(state))); }
    if (operation === 'request-reset' && result.status === 200) {
        state.oldSession = await context.storageState();
        writeFileSync(stateFile, crypt(JSON.stringify(state)));
        const copied = spawnSync('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command', 'Set-Clipboard -Value ([Console]::In.ReadToEnd())'], { input: state.newPassword, encoding: 'utf8' });
        if (copied.status !== 0) throw new Error('임시 비밀번호를 클립보드에 복사하지 못했습니다. 메일은 재발송하지 마세요.');
        console.log('임시 새 비밀번호를 클립보드에 복사했습니다.');
    }
} finally { await browser.close(); }
